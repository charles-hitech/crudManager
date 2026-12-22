<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireMasterPin;
use App\Support\ColumnCrypt;
use App\Support\EncryptionAnalysis;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Models\CrudWidget;
use Modules\Settings\Services\ColumnEncryptor;
use Modules\Settings\Services\CrudSchemaMapper;
use Modules\Settings\Services\SchemaAudit;
use Modules\Settings\Services\SchemaInspector;
use Modules\Settings\Services\SensitiveColumnScanner;

/**
 * Settings > Data Protection (system super admin only, same gate as Data Studio): choose which columns are stored
 * encrypted in the database. Existing rows are converted right away (small tables) or with `php artisan data:encrypt`.
 */
class DataProtectionController extends Controller
{
    /** More plain rows than this are converted from the command line, not inside a web request. */
    private const MAX_WEB_ROWS = 50000;

    private function guard(Request $request): void
    {
        abort_unless($request->user()?->canManageMaintenance(), 403, 'Only a system super admin can open Data Protection.');
    }

    public function index(Request $request)
    {
        $this->guard($request);
        $registry = ColumnCrypt::registry();

        $groups = [];
        foreach (ColumnCrypt::CATALOG as $table => $cols) {
            foreach ($cols as $c => $kind) {
                $groups[$table][$c] = ['column' => $c, 'kind' => $kind, 'source' => 'list'];
            }
        }
        foreach ($this->studioColumns() as $table => $cols) {
            foreach ($cols as $c) {
                $groups[$table][$c['name']] ??= ['column' => $c['name'], 'kind' => ColumnCrypt::kindOf($table, $c['name']), 'source' => 'studio'];
            }
        }
        // Columns the scan found by name (email / phone / address / bank / ...): offered too, with their risk.
        $scan = SensitiveColumnScanner::scan();
        $risk = [];
        foreach ($scan['items'] as $i) {
            $risk[$i['table'].'.'.$i['column']] = $i['risk'];
            $groups[$i['table']][$i['column']] ??= ['column' => $i['column'], 'kind' => $i['kind'], 'source' => 'scan'];
        }
        // A column that is encrypted but no longer offered (screen deleted) must stay visible so it can be switched off.
        foreach ($registry as $table => $cols) {
            foreach ($cols as $c) {
                $groups[$table][$c] ??= ['column' => $c, 'kind' => ColumnCrypt::kindOf($table, $c), 'source' => 'studio'];
            }
        }

        $pairs = [];
        foreach ($groups as $table => $cols) {
            foreach ($cols as $c) {
                $pairs[] = [$table, $c['column']];
            }
        }
        $stats = [];
        foreach (ColumnEncryptor::overview($pairs) as $s) {
            $stats[$s['table'].'.'.$s['column']] = $s;
        }

        $tables = [];
        ksort($groups);
        foreach ($groups as $table => $cols) {
            $studio = isset($this->studioColumns()[$table]);
            $tables[] = ['table' => $table, 'group' => isset(ColumnCrypt::CATALOG[$table]) ? 'list' : ($studio ? 'studio' : 'scan'), 'columns' => array_values(array_map(fn ($c) => $c + [
                'risk' => $risk[$table.'.'.$c['column']] ?? null,
                'encrypted' => ColumnCrypt::isEncrypted($table, $c['column']),
                'stats' => $stats[$table.'.'.$c['column']] ?? null,
            ], $cols))];
        }

        return Inertia::render('Settings::DataProtection/Index', [
            'pageTitle' => 'Data Protection',
            'tables' => $tables,
            'keySet' => (bool) config('app.key'),
            'enabled' => AppSetting::dataProtectionEnabled(),
            'analysis' => EncryptionAnalysis::run(),
            'scan' => AppSetting::dataProtectionEnabled() ? $scan : null,
            'maxWebRows' => self::MAX_WEB_ROWS,
        ]);
    }

    /**
     * GET ?table=&column=[&reveal=1]: up to 5 newest values of one column as they are STORED in the shared database and as the
     * app SHOWS them (masked; the real value only with reveal=1, which is written to the activity log).
     */
    public function preview(Request $request)
    {
        $this->guard($request);
        $table = (string) $request->query('table', '');
        $column = (string) $request->query('column', '');
        $this->assertEligible($table, $column);
        $reveal = $request->boolean('reveal');
        if ($reveal && ($denied = RequireMasterPin::verify($request))) {
            return $denied; // showing real values needs the master password
        }

        $db = DB::connection();
        $schema = $db->getSchemaBuilder();
        if (! $schema->hasTable($table) || ! $schema->hasColumn($table, $column)) {
            return response()->json(['rows' => [], 'message' => 'This column is not in the shared database yet.']);
        }
        $kind = ColumnCrypt::kindOf($table, $column);
        $q = $db->table($table)->whereNotNull($column)->where($column, '<>', '');
        $rows = $schema->hasColumn($table, 'id') ? $q->orderByDesc('id')->limit(5)->get(['id', $column]) : $q->limit(5)->get([$column]);

        $out = [];
        foreach ($rows as $r) {
            $stored = (string) $r->{$column};
            $plain = (string) ColumnCrypt::decrypt($stored);
            $out[] = [
                'id' => $r->id ?? null,
                'encrypted' => ColumnCrypt::isCipher($stored),
                'stored' => mb_strlen($stored) > 44 ? mb_substr($stored, 0, 44).'...' : $stored,
                'masked' => ColumnCrypt::mask($kind, $plain),
                'plain' => $reveal ? $plain : null,
            ];
        }
        if ($reveal && $out) {
            SchemaAudit::record($request, 'crud', 'encryption_revealed', "Data Protection: real values of $table.$column shown (".count($out).' row(s))', ['table' => $table, 'column' => $column], ActivityLogger::WARNING);
        }

        return response()->json(['rows' => $out, 'revealed' => $reveal && $out !== []])->header('Cache-Control', 'no-store');
    }

    /** POST: scan the tables again now (the scan is cached for 10 minutes otherwise). */
    public function rescan(Request $request)
    {
        $this->guard($request);
        SensitiveColumnScanner::forget();

        return response()->json(['scan' => SensitiveColumnScanner::scan()])->header('Cache-Control', 'no-store');
    }

    /** POST {columns: {table: [column, ...]}} = the columns that must be encrypted from now on. */
    public function save(Request $request)
    {
        $this->guard($request);
        abort_unless(config('app.key'), 422, 'APP_KEY is not set: encrypted data could never be read again.');
        $data = $request->validate(['columns' => ['present', 'array'], 'columns.*' => ['array'], 'columns.*.*' => ['string', 'max:120']]);

        $want = [];
        foreach ($data['columns'] as $table => $cols) {
            foreach (array_unique($cols) as $c) {
                $this->assertEligible((string) $table, (string) $c);
                $want[$table][] = $c;
            }
        }

        return $this->apply($request, $want);
    }

    /**
     * Make the registry equal to $want ({table: [columns]}): converts the stored rows of every database (or refuses a big table), then
     * records the new registry. Shared by Settings > Data Protection and the per-column switch of Data Studio.
     *
     * @param  array<string,list<string>>  $want
     */
    public function apply(Request $request, array $want)
    {
        $have = ColumnCrypt::registry();
        $enable = [];
        $disable = [];
        foreach ($want as $t => $cols) {
            foreach (array_diff($cols, $have[$t] ?? []) as $c) {
                $enable[] = [$t, $c];
            }
        }
        foreach ($have as $t => $cols) {
            foreach (array_diff($cols, $want[$t] ?? []) as $c) {
                $disable[] = [$t, $c];
            }
        }
        if (! $enable && ! $disable) {
            return response()->json(['ok' => true, 'message' => 'Nothing changed.', 'results' => []]);
        }

        // Large tables are converted with the command (a web request would time out half way).
        $heavy = 0;
        foreach (ColumnEncryptor::overview($enable) as $s) {
            $heavy += $s['plain'];
        }
        foreach (ColumnEncryptor::overview($disable) as $s) {
            $heavy += $s['encrypted'];
        }
        if ($heavy > self::MAX_WEB_ROWS) {
            return response()->json(['message' => "$heavy rows would be converted. Run php artisan data:encrypt (see --status and --dry-run) from the server instead; it can take a while."], 422);
        }

        set_time_limit(600);
        SensitiveColumnScanner::forget();
        $results = [];
        $failed = [];

        // Switching OFF: stop encrypting new writes first, then turn the stored values back into plain text.
        if ($disable) {
            $this->storeRegistry($this->without($have, $disable));
            foreach ($this->convertAll($disable, true, $results) as $f) {
                $failed[] = $f;
            }
        }
        // Switching ON: convert what exists first; a column joins the registry only after every database converted cleanly.
        $current = ColumnCrypt::registry();
        foreach ($enable as $pair) {
            $problems = $this->convertAll([$pair], false, $results);
            if ($problems) {
                $failed = array_merge($failed, $problems);

                continue;
            }
            $current[$pair[0]] = array_values(array_unique(array_merge($current[$pair[0]] ?? [], [$pair[1]])));
            $this->storeRegistry($current);
        }

        // One activity-log line per column that was switched on or off (who / when / IP come from SchemaAudit), with the rows converted
        // per database, and one more line for every problem. The wrong-PIN attempts are logged by the master.pin middleware.
        $registryNow = ColumnCrypt::registry();
        foreach ([[$enable, 'on', 'encryption_enabled', 'switched ON (stored encrypted)'], [$disable, 'off', 'encryption_disabled', 'switched OFF (stored as plain text)']] as [$pairs, $dir, $event, $text]) {
            foreach ($pairs as [$t, $c]) {
                $mine = array_values(array_filter($results, fn ($x) => $x['table'] === $t && $x['column'] === $c));
                $done = $dir === 'on' ? in_array($c, $registryNow[$t] ?? [], true) : ! in_array($c, $registryNow[$t] ?? [], true);
                SchemaAudit::record($request, 'crud', $done ? $event : 'encryption_failed', "Data Protection: $t.$c ".($done ? $text : 'could not be switched '.strtoupper($dir)), [
                    'table' => $t, 'column' => $c,
                    'rows_converted' => array_sum(array_column($mine, 'changed')),
                    'per_database' => implode('; ', array_map(fn ($x) => $x['where'].' = '.$x['changed'], $mine)),
                ], $done ? ActivityLogger::INFO : ActivityLogger::WARNING);
            }
        }
        foreach ($failed as $problem) {
            SchemaAudit::record($request, 'crud', 'encryption_problem', 'Data Protection: '.$problem, [], ActivityLogger::WARNING);
        }

        if ($failed) {
            return response()->json(['message' => implode(' ', array_slice($failed, 0, 3)), 'results' => $results], 422);
        }

        return response()->json(['ok' => true, 'message' => 'Saved. '.count($enable).' column(s) now encrypted, '.count($disable).' back to plain text.', 'results' => $results]);
    }

    /** @param  list<array{0:string,1:string}>  $pairs */
    private function convertAll(array $pairs, bool $decrypt, array &$results): array
    {
        $problems = [];
        foreach (ColumnEncryptor::targets() as $target) {
            $target['run'](function (Connection $db) use ($pairs, $decrypt, $target, &$results, &$problems) {
                foreach ($pairs as [$table, $column]) {
                    try {
                        $r = ColumnEncryptor::convert($db, $table, $column, $decrypt);
                    } catch (\Throwable $e) {
                        $problems[] = "{$target['label']}: $table.$column: ".$e->getMessage();

                        continue;
                    }
                    $results[] = ['where' => $target['label'], 'table' => $table, 'column' => $column, 'changed' => $r['changed'], 'failed' => $r['failed']];
                    if ($r['failed']) {
                        $problems[] = "{$target['label']}: {$r['failed']} value(s) of $table.$column could not be converted and were left unchanged.";
                    }
                }
            });
        }

        return $problems;
    }

    private function without(array $registry, array $pairs): array
    {
        foreach ($pairs as [$t, $c]) {
            $registry[$t] = array_values(array_diff($registry[$t] ?? [], [$c]));
            if (! $registry[$t]) {
                unset($registry[$t]);
            }
        }

        return $registry;
    }

    private function storeRegistry(array $registry): void
    {
        AppSetting::setMany([ColumnCrypt::SETTING_KEY => json_encode($registry, JSON_UNESCAPED_SLASHES)], true);
        ColumnCrypt::useRegistry(null);
    }

    /** A column that is not in the offered list, or is not plain text, or holds secrets / keys, is refused. */
    private function assertEligible(string $table, string $column): void
    {
        $listed = isset(ColumnCrypt::CATALOG[$table][$column]);
        $fromStudio = isset($this->studioColumns()[$table]) && collect($this->studioColumns()[$table])->contains('name', $column);
        $already = in_array($column, ColumnCrypt::registry()[$table] ?? [], true);
        $scanned = collect(SensitiveColumnScanner::scan()['items'])->contains(fn ($i) => $i['table'] === $table && $i['column'] === $column);
        abort_unless($listed || $fromStudio || $already || $scanned, 422, "$table.$column is not available for encryption.");
        abort_if(in_array($table, CrudSchemaMapper::BLOCKED_TABLES, true) || $table === 'users', 422, "$table cannot be encrypted from here.");
        abort_unless(preg_match('/^[A-Za-z0-9_]+$/', $table.$column) === 1, 422, 'Invalid name.');
    }

    /**
     * Text columns of the tables that have a Data Studio screen (and are tenant data tables), for "add a column".
     *
     * @return array<string,list<array{name:string,type:string}>>
     */
    private function studioColumns(): array
    {
        static $memo = null;
        if ($memo !== null) {
            return $memo;
        }
        $allowed = SchemaInspector::allowedTables();
        $tables = CrudWidget::query()->pluck('table_name')->unique()->filter(fn ($t) => in_array($t, $allowed, true) && ! in_array($t, CrudSchemaMapper::BLOCKED_TABLES, true))->values();
        $out = [];
        foreach ($tables as $t) {
            try {
                $schema = SchemaInspector::table($t, true);
            } catch (\Throwable) {
                continue;
            }
            $pk = CrudSchemaMapper::primaryKey($schema['indexes'], $schema['columns']);
            $uniqueCols = [];
            foreach ($schema['indexes'] as $idx) {
                if (! empty($idx['unique'])) {
                    $uniqueCols = array_merge($uniqueCols, $idx['columns']);
                }
            }
            foreach ($schema['columns'] as $name => $c) {
                $isText = (bool) preg_match('/^(varchar|char|text|mediumtext|longtext)/i', $c['type']);
                if ($isText && $name !== $pk && ! in_array($name, ['company_id', 'mode'], true) && ! in_array($name, $uniqueCols, true) && ! CrudSchemaMapper::isSecretColumn($name) && ! str_ends_with($name, '_bidx') && ! str_contains($name, '_bidx_')) {
                    $out[$t][] = ['name' => $name, 'type' => $c['type']];
                }
            }
        }

        return $memo = $out;
    }
}
