<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireMasterPin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Services\BackupManager;
use Modules\Settings\Services\BackupRemote;
use Modules\Settings\Services\DatabaseRestorer;
use Modules\Settings\Services\DatabaseDumper;
use Modules\Settings\Services\RowDeleter;
use Modules\Settings\Services\RowEditor;
use Modules\Settings\Services\SchemaAudit;
use Modules\Settings\Services\SchemaChangeException;
use Modules\Settings\Services\SchemaInspector;
use Modules\Settings\Services\SqlCreateTableParser;
use Modules\Settings\Services\SqlQueryGuard;
use Modules\Settings\Services\SqlQueryRunner;
use Modules\Settings\Services\TableExporter;
use Modules\Settings\Services\TableSearcher;
use Modules\Settings\Services\TableOperations;
use Modules\Settings\Services\UiMigrator;

/**
 * Tools of the Migrations & schema page that sit beside "Schema change": import a CREATE TABLE (read-only: it only fills the
 * create-table form), export a table, run a SELECT, delete picked rows. System super admin only, and only while the migrations
 * switch is on (same gate as the Schema change card). Deleting and exporting data need the master password and are audit-logged.
 */
class SchemaToolsController extends Controller
{
    private function authorizeTools(Request $request): void
    {
        abort_unless($request->user()?->canManageMaintenance(), 403, 'Only a system super admin can use these tools.');
        abort_unless(UiMigrator::toolsEnabled(), 404);
    }

    private function fail(SchemaChangeException $e, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => [$e->field => [$e->getMessage()]]], $status);
    }

    /** GET: every table with its approximate rows and whether it is protected (pickers of Export and the query tool). */
    public function tables(Request $request): JsonResponse
    {
        $this->authorizeTools($request);

        return response()->json(['tables' => TableExporter::tables(), 'max_rows' => TableExporter::maxRows()])->header('Cache-Control', 'no-store');
    }

    /** POST {sql}: the CREATE TABLE statements in it as create-table forms (nothing is written). */
    public function import(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['sql' => ['required', 'string', 'max:'.SqlCreateTableParser::MAX_SQL]], ['sql.required' => 'Paste or upload a CREATE TABLE statement.']);

        $tables = SqlCreateTableParser::parse($d['sql']);
        if (! $tables) {
            return response()->json(['success' => false, 'message' => 'No CREATE TABLE statement found. Paste the output of "SHOW CREATE TABLE" or a phpMyAdmin / mysqldump structure export.'], 422);
        }
        foreach ($tables as &$t) {
            $t['exists'] = SchemaInspector::tableExists($t['name']);
        }
        unset($t);
        SchemaAudit::record($request, SchemaAudit::SCHEMA, 'structure_imported', 'Table structure read from pasted SQL: '.implode(', ', array_column($tables, 'name')), ['tables' => implode(', ', array_column($tables, 'name'))], ActivityLogger::INFO);

        return response()->json(['tables' => $tables]);
    }

    /** GET ?table=: the columns of a table with their kind, enum options and whether they can be searched (Search tab). */
    public function searchColumns(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['table' => ['required', 'string', 'max:64']]);

        try {
            return response()->json(['columns' => TableSearcher::columns($d['table']), 'operators' => array_keys(TableSearcher::OPERATORS)])->header('Cache-Control', 'no-store');
        } catch (SchemaChangeException $e) {
            return $this->fail($e);
        }
    }

    /** POST {table, filters[], page, per_page, sort, dir}: read-only, paginated table search (phpMyAdmin "Table search"). */
    public function searchRun(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate([
            'table' => ['required', 'string', 'max:64'],
            'filters' => ['nullable', 'array', 'max:'.TableSearcher::MAX_FILTERS],
            'filters.*' => ['array'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer'],
            'sort' => ['nullable', 'string', 'max:64'],
            'dir' => ['nullable', 'in:asc,desc'],
        ]);

        try {
            $r = TableSearcher::run($d['table'], $d['filters'] ?? [], (int) ($d['page'] ?? 1), (int) ($d['per_page'] ?? SqlQueryRunner::DEFAULT_PAGE_SIZE), $d['sort'] ?? null, $d['dir'] ?? 'asc');
        } catch (SchemaChangeException $e) {
            SchemaAudit::record($request, SchemaAudit::DATABASE, 'search_refused', "Table search refused on {$d['table']}: ".$e->getMessage(), ['table' => $d['table']], ActivityLogger::INFO);

            return $this->fail($e);
        }
        SchemaAudit::record($request, SchemaAudit::DATABASE, 'search_run', "Table search on {$d['table']}: {$r['total']} row(s)", [
            'table' => $d['table'], 'filters' => implode(', ', array_map(fn ($u) => $u['column'].' '.$u['op'], $r['used'])) ?: 'none', 'rows' => $r['total'],
        ], ActivityLogger::INFO);

        return response()->json($r)->header('Cache-Control', 'no-store');
    }
    /** POST {sql}: run one SELECT (read only, 500 rows). */
    public function query(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['sql' => ['required', 'string', 'max:6000'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer']], ['sql.required' => 'Type a SELECT query.']);

        try {
            $r = SqlQueryRunner::page($d['sql'], (int) ($d['page'] ?? 1), (int) ($d['per_page'] ?? SqlQueryRunner::DEFAULT_PAGE_SIZE));
        } catch (SchemaChangeException $e) {
            SchemaAudit::record($request, SchemaAudit::DATABASE, 'query_refused', 'SQL query refused: '.$e->getMessage(), ['sql' => $d['sql']], ActivityLogger::INFO);

            return $this->fail($e);
        }
        SchemaAudit::record($request, SchemaAudit::DATABASE, 'query_run', 'SQL query run: '.$r['total'].' row(s) in '.$r['ms'].' ms', ['sql' => $d['sql'], 'rows' => $r['total'], 'page' => $r['page']], ActivityLogger::INFO);

        return response()->json($r)->header('Cache-Control', 'no-store');
    }

    /** POST {table, ids[]}: delete picked rows by primary key. Master password. */
    public function deleteRows(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['table' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/'], 'ids' => ['required', 'array', 'min:1', 'max:'.RowDeleter::MAX_IDS], 'ids.*' => ['required']]);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }

        try {
            $r = RowDeleter::delete($d['table'], $d['ids']);
        } catch (SchemaChangeException $e) {
            SchemaAudit::record($request, SchemaAudit::DATABASE, 'rows_delete_refused', 'Row delete refused on '.$d['table'].': '.$e->getMessage(), ['table' => $d['table']], ActivityLogger::WARNING);

            return $this->fail($e);
        }
        SchemaAudit::record($request, SchemaAudit::DATABASE, 'rows_deleted', "Deleted {$r['deleted']} row(s) from {$r['table']} (by {$r['pk']})", [
            'table' => $r['table'], 'pk' => $r['pk'], 'deleted' => $r['deleted'], 'ids' => implode(',', array_map('strval', $d['ids'])),
            // What the rows contained (secrets and ciphertext hidden), so they can be put back by hand if it was a mistake.
            'sql' => json_encode($r['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        ], ActivityLogger::WARNING);

        return response()->json(['ok' => true, 'deleted' => $r['deleted']]);
    }

    /** GET {table, id}: one row with a description of each column (read only, nothing is changed). */
    public function showRow(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['table' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/'], 'id' => ['required', 'string', 'max:64']]);
        try {
            return response()->json(RowEditor::load($d['table'], $d['id']))->header('Cache-Control', 'no-store');
        } catch (SchemaChangeException $e) {
            return $this->fail($e);
        }
    }

    /** POST {table, id, values{column: value}}: change columns of one row. Master password. */
    public function updateRow(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['table' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/'], 'id' => ['required', 'string', 'max:64'], 'values' => ['required', 'array', 'min:1', 'max:200']]);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }

        try {
            $r = RowEditor::update($d['table'], $d['id'], $d['values']);
        } catch (SchemaChangeException $e) {
            SchemaAudit::record($request, SchemaAudit::DATABASE, 'row_update_refused', 'Row update refused on '.$d['table'].': '.$e->getMessage(), ['table' => $d['table']], ActivityLogger::WARNING);

            return $this->fail($e);
        }
        SchemaAudit::record($request, SchemaAudit::DATABASE, 'row_updated', "Updated ".implode(', ', array_keys($r['changes']))." of {$r['table']} ({$r['pk']} = {$d['id']})", [
            'table' => $r['table'], 'pk' => $r['pk'], 'id' => $d['id'],
            // column => [before, after] (secrets and ciphertext hidden)
            'sql' => json_encode($r['changes'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        ], ActivityLogger::WARNING);

        return response()->json(['ok' => true, 'changes' => $r['changes']]);
    }

    /** POST {sql, kind: csv|sql}: the full result of a SELECT as a download. Master password. */
    public function exportQuery(Request $request)
    {
        $this->authorizeTools($request);
        $d = $request->validate(['sql' => ['required', 'string', 'max:20000'], 'kind' => ['required', 'string', 'in:csv,sql']]);
        try {
            $g = SqlQueryGuard::check($d['sql'], DB::connection()->getDatabaseName());
        } catch (SchemaChangeException $e) {
            return $this->fail($e);
        }
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }

        $kind = $d['kind'];
        $sql = $d['sql'];
        $name = 'query_'.($g['table'] ?: 'result').'_'.now()->format('Ymd_His').'.'.$kind;
        $user = $request->user();
        $ip = $request->ip();

        return response()->streamDownload(function () use ($sql, $kind, $user, $ip) {
            $bytes = 0;
            try {
                $res = SqlQueryRunner::export($sql, $kind, function (string $chunk) use (&$bytes) {
                    $bytes += strlen($chunk);
                    echo $chunk;
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                });
            } catch (SchemaChangeException $e) {
                echo "\n-- Export failed: ".$e->getMessage()."\n";

                return;
            }
            try {
                app(ActivityLogger::class)->log(ActivityLogger::WARNING, "SQL query result exported ($kind): {$res['rows']} row(s), $bytes bytes", SchemaAudit::DATABASE, [
                    'event' => 'query_exported', 'kind' => $kind, 'rows' => $res['rows'], 'bytes' => $bytes, 'table' => $res['table'], 'sql' => mb_substr($sql, 0, 2000),
                    'user' => $user?->username, 'ip' => $ip,
                ], $user?->id !== null ? (string) $user->id : null);
            } catch (\Throwable) {
            }
        }, $name, ['Content-Type' => $kind === 'csv' ? 'text/csv; charset=UTF-8' : 'application/sql; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** GET {table}: options of one table and the values the Operations forms may choose from. */
    public function opsInfo(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['table' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/']]);
        try {
            return response()->json(TableOperations::info($d['table']))->header('Cache-Control', 'no-store');
        } catch (SchemaChangeException $e) {
            return $this->fail($e);
        }
    }

    /** GET {table}: the columns of a table with key flags (phpMyAdmin "Structure"). */
    public function opsStructure(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['table' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/']]);
        try {
            return response()->json(TableOperations::structure($d['table']))->header('Cache-Control', 'no-store');
        } catch (SchemaChangeException $e) {
            return $this->fail($e);
        }
    }

    /**
     * POST {action: rename|options|copy|truncate|delete|drop|column_change|column_drop, table, ...}: phpMyAdmin-style table operations. Master password.
     * truncate / delete / drop also need confirm_name = the table name.
     */
    public function opsRun(Request $request, string $action): JsonResponse
    {
        $this->authorizeTools($request);
        abort_unless(in_array($action, ['rename', 'options', 'copy', 'truncate', 'delete', 'drop', 'column_change', 'column_drop'], true), 404);
        $d = $request->validate([
            'column' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/'],
            'col_name' => ['nullable', 'string', 'max:64'],
            'col_type' => ['nullable', 'string', 'max:2000'],
            'col_unsigned' => ['nullable', 'boolean'],
            'col_collation' => ['nullable', 'string', 'max:64'],
            'col_null' => ['nullable', 'boolean'],
            'col_default_kind' => ['nullable', 'string', 'max:20'],
            'col_default' => ['nullable', 'string', 'max:255'],
            'col_comment' => ['nullable', 'string', 'max:1024'],
            'table' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/'],
            'new_name' => ['nullable', 'string', 'max:64'],
            'confirm_name' => ['nullable', 'string', 'max:64'],
            'comment' => ['nullable', 'string', 'max:2048'],
            'engine' => ['nullable', 'string', 'max:32'],
            'collation' => ['nullable', 'string', 'max:64'],
            'convert_columns' => ['nullable', 'boolean'],
            'auto_increment' => ['nullable', 'integer', 'min:1'],
            'row_format' => ['nullable', 'string', 'max:16'],
            'mode' => ['nullable', 'string', 'max:20'],
            'drop_target' => ['nullable', 'boolean'],
            'with_auto_increment' => ['nullable', 'boolean'],
            'with_constraints' => ['nullable', 'boolean'],
        ]);
        $table = strtolower($d['table']);
        $column = (string) ($d['column'] ?? '');
        if (in_array($action, ['column_change', 'column_drop'], true) && $column === '') {
            return response()->json(['success' => false, 'message' => 'Choose a column.', 'errors' => ['column' => ['Choose a column.']]], 422);
        }
        // What must be typed to confirm: the column name for column_drop, the table name for the table-wide destructive actions.
        $expect = $action === 'column_drop' ? strtolower($column) : $table;
        if (in_array($action, ['truncate', 'delete', 'drop', 'column_drop'], true) && strtolower((string) ($d['confirm_name'] ?? '')) !== $expect) {
            SchemaAudit::record($request, SchemaAudit::SCHEMA, "table_{$action}_refused", "Table $action refused on $table: the confirmation name did not match", ['table' => $table, 'column' => $column], ActivityLogger::WARNING);
            $what = $action === 'column_drop' ? 'column' : 'table';

            return response()->json(['success' => false, 'message' => "Type the $what name to confirm.", 'errors' => ['confirm_name' => ["Type the $what name to confirm."]]], 422);
        }
        if ($denied = RequireMasterPin::verify($request)) {
            SchemaAudit::record($request, SchemaAudit::SCHEMA, "table_{$action}_pin_denied", "Table $action on $table not done: wrong or missing master password", ['table' => $table], ActivityLogger::WARNING);

            return $denied;
        }

        $before = SchemaInspector::createStatement($table);
        try {
            $r = match ($action) {
                'rename' => TableOperations::rename($table, (string) ($d['new_name'] ?? '')),
                'options' => TableOperations::options($table, [
                    'comment' => $d['comment'] ?? null, 'engine' => $d['engine'] ?? null, 'collation' => $d['collation'] ?? null,
                    'convert_columns' => (bool) ($d['convert_columns'] ?? false), 'auto_increment' => $d['auto_increment'] ?? null, 'row_format' => $d['row_format'] ?? null,
                ]),
                'copy' => TableOperations::copy($table, (string) ($d['new_name'] ?? ''), (string) ($d['mode'] ?? ''), (bool) ($d['drop_target'] ?? false), (bool) ($d['with_auto_increment'] ?? false), (bool) ($d['with_constraints'] ?? true)),
                'truncate' => TableOperations::truncate($table),
                'delete' => TableOperations::deleteAll($table),
                'drop' => TableOperations::drop($table),
                'column_change' => TableOperations::changeColumn($table, $column, [
                    'name' => $d['col_name'] ?? $column, 'type' => $d['col_type'] ?? '', 'unsigned' => (bool) ($d['col_unsigned'] ?? false),
                    'collation' => $d['col_collation'] ?? null, 'nullable' => (bool) ($d['col_null'] ?? false),
                    'default_kind' => $d['col_default_kind'] ?? 'none', 'default' => $d['col_default'] ?? null, 'comment' => $d['col_comment'] ?? '',
                ]),
                'column_drop' => TableOperations::dropColumn($table, $column),
            };
        } catch (SchemaChangeException $e) {
            SchemaAudit::record($request, SchemaAudit::SCHEMA, "table_{$action}_refused", "Table $action refused on $table: ".$e->getMessage(), ['table' => $table], ActivityLogger::WARNING);

            return $this->fail($e);
        }

        $msg = match ($action) {
            'rename' => "Table $table renamed to ".strtolower((string) $d['new_name']),
            'options' => "Table options of $table changed",
            'copy' => "Table $table copied to {$r['target']} ({$d['mode']})",
            'truncate' => "Table $table emptied (TRUNCATE)",
            'delete' => "Table $table emptied (DELETE FROM, {$r['deleted']} row(s))",
            'drop' => "Table $table dropped",
            'column_change' => "Column {$column} of $table changed".(strcasecmp($r['column'], $column) !== 0 ? " (renamed to {$r['column']})" : ''),
            'column_drop' => "Column {$r['column']} dropped from $table",
        };
        SchemaAudit::record($request, SchemaAudit::SCHEMA, "table_{$action}", $msg, [
            'table' => $table, 'sql' => $r['sql'].($before && in_array($action, ['drop', 'options', 'rename', 'column_change', 'column_drop'], true) ? "\n-- before:\n".$before : ''),
        ], ActivityLogger::WARNING);

        return response()->json(['ok' => true, 'message' => $msg, 'target' => $r['target'] ?? ($action === 'rename' ? strtolower((string) $d['new_name']) : null), 'rows' => $r['rows'] ?? ($r['deleted'] ?? null)]);
    }

    /** POST {table, kind}: download. Structure is open; data (csv / sql) needs the master password. */
    public function export(Request $request)
    {
        $this->authorizeTools($request);
        $d = $request->validate(['table' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/'], 'kind' => ['required', 'string']]);
        try {
            TableExporter::assertExportable($d['table'], $d['kind']);
        } catch (SchemaChangeException $e) {
            return $this->fail($e);
        }
        if ($d['kind'] !== 'structure' && ($denied = RequireMasterPin::verify($request))) {
            return $denied;
        }

        $table = strtolower($d['table']);
        $kind = $d['kind'];
        $ext = $kind === 'csv' ? 'csv' : 'sql';
        $name = $table.($kind === 'structure' ? '_structure' : ($kind === 'sql' ? '_backup' : '')).'_'.now()->format('Ymd_His').'.'.$ext;
        $user = $request->user();
        $ip = $request->ip();

        return response()->streamDownload(function () use ($table, $kind, $user, $ip) {
            $bytes = 0;
            $res = TableExporter::stream($table, $kind, function (string $chunk) use (&$bytes) {
                $bytes += strlen($chunk);
                echo $chunk;
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            });
            try {
                app(ActivityLogger::class)->log($kind === 'structure' ? ActivityLogger::INFO : ActivityLogger::WARNING, "Table $table exported ($kind): {$res['rows']} row(s), $bytes bytes", SchemaAudit::DATABASE, [
                    'event' => 'table_exported', 'table' => $table, 'kind' => $kind, 'rows' => $res['rows'], 'bytes' => $bytes, 'masked' => implode(',', $res['masked']), 'stopped_at_limit' => $res['stopped'],
                    'user' => $user?->username, 'ip' => $ip,
                ], $user?->id !== null ? (string) $user->id : null);
            } catch (\Throwable) {
            }
        }, $name, ['Content-Type' => $kind === 'csv' ? 'text/csv; charset=UTF-8' : 'application/sql; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    // ---- Backup: full database export + stored backups ----

    /** The master password check; a wrong / missing one is written to the Activity Log (who, from where, for which action). */
    private function pin(Request $request, string $action): ?JsonResponse
    {
        $denied = RequireMasterPin::verify($request);
        if ($denied) {
            $this->audit($request, \Illuminate\Support\Str::snake($action).'_pin_denied', 'Not done ('.str_replace('_', ' ', \Illuminate\Support\Str::snake($action)).'): wrong or missing master password', ['file' => (string) $request->input('file', '')]);
        }

        return $denied;
    }

    private function audit(Request $request, string $event, string $message, array $ctx = [], string $level = ActivityLogger::WARNING): void
    {
        SchemaAudit::record($request, SchemaAudit::DATABASE, $event, $message, $ctx, $level);
    }

    /** GET: stored backups, settings, disk info, companies with their own database and the cron job's schedule. */
    public function backupIndex(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $cron = [];
        try {
            $job = collect(\App\Support\CronJobs::jobs())->firstWhere('key', 'db_backup');
            if ($job) {
                $cron = ['enabled' => \App\Support\CronJobs::enabled($job), 'schedule' => \App\Support\CronJobs::scheduleText($job), 'last' => \App\Support\CronJobs::lastRun($job)];
            }
        } catch (\Throwable) {
        }

        return response()->json([
            'backups' => BackupManager::list(),
            'settings' => BackupManager::settings(),
            'disk' => BackupManager::disk_info(),
            'running' => BackupManager::running(),
            'zlib' => function_exists('gzopen'),
            'companies' => BackupManager::tenantCompanies()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'db' => $c->db_name])->values(),
            'cron' => $cron ?: null,
            'remote' => BackupRemote::settings(),
            'restore' => DatabaseRestorer::progress(),
        ])->header('Cache-Control', 'no-store');
    }

    /** POST {scope}: back up now to the server (master password). */
    public function backupRun(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['scope' => ['required', 'in:central,tenants,all']]);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        $r = BackupManager::run($d['scope'], 'manual', $request->user()?->username);
        if ($r['busy']) {
            $this->audit($request, 'backup_busy', 'Backup not started: another backup is already running', ['scope' => $d['scope']]);

            return response()->json(['success' => false, 'message' => 'Another backup is already running. Try again in a moment.'], 409);
        }
        foreach ($r['results'] as $x) {
            $x['ok']
                ? $this->audit($request, 'backup_created', "Database backup created: {$x['file']} ({$x['tables']} tables, {$x['rows']} rows)", ['file' => $x['file'], 'bytes' => $x['size'], 'seconds' => $x['seconds']], ActivityLogger::INFO)
                : $this->audit($request, 'backup_failed', "Database backup failed ({$x['label']}): {$x['error']}", ['target' => $x['dir']], ActivityLogger::ERROR);
        }
        \App\Support\Realtime::tables();

        return response()->json(['success' => $r['ok'], 'message' => $r['ok'] ? 'Backup created.' : 'Backup failed: '.collect($r['results'])->pluck('error')->filter()->implode('; '), 'results' => $r['results'], 'backups' => BackupManager::list()], $r['ok'] ? 200 : 500);
    }

    /** POST {keep_count, keep_days, include_tenants, gzip, skip_data}. */
    public function backupSettings(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate([
            'keep_count' => ['required', 'integer', 'min:0', 'max:365'], 'keep_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'include_tenants' => ['required', 'boolean'], 'gzip' => ['required', 'boolean'], 'skip_data' => ['nullable', 'string', 'max:500'],
        ]);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        BackupManager::saveSettings($d);
        $this->audit($request, 'backup_settings', 'Backup settings changed (keep '.$d['keep_count'].' / '.$d['keep_days'].' days).', ['settings' => json_encode($d)], ActivityLogger::INFO);

        return response()->json(['success' => true, 'settings' => BackupManager::settings()]);
    }

    /** POST {file}: download a stored backup (master password). */
    public function backupDownload(Request $request)
    {
        $this->authorizeTools($request);
        $d = $request->validate(['file' => ['required', 'string', 'max:120']]);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        $path = BackupManager::resolve($d['file']);
        if (! $path) {
            return response()->json(['success' => false, 'message' => 'That backup no longer exists.'], 404);
        }
        $this->audit($request, 'backup_downloaded', "Backup downloaded: {$d['file']}", ['file' => $d['file']]);

        return response()->download($path, basename($path), ['Content-Type' => str_ends_with($path, '.gz') ? 'application/gzip' : 'application/sql', 'Cache-Control' => 'no-store']);
    }

    /** POST {file}: delete a stored backup (master password). */
    public function backupDelete(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['file' => ['required', 'string', 'max:120']]);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        if (! BackupManager::delete($d['file'])) {
            return response()->json(['success' => false, 'message' => 'That backup no longer exists.'], 404);
        }
        $this->audit($request, 'backup_deleted', "Backup deleted: {$d['file']}", ['file' => $d['file']]);

        return response()->json(['success' => true, 'backups' => BackupManager::list()]);
    }

    /** POST {files[]}: delete the ticked backups (master password). */
    public function backupDeleteMany(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['files' => ['required', 'array', 'min:1', 'max:200'], 'files.*' => ['required', 'string', 'max:120']]);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        $done = [];
        foreach (array_unique($d['files']) as $f) {
            if (BackupManager::delete($f)) {
                $done[] = $f;
            }
        }
        $this->audit($request, 'backup_deleted', 'Backups deleted: '.count($done).' file(s)', ['files' => implode(', ', $done)]);

        return response()->json(['success' => true, 'removed' => count($done), 'backups' => BackupManager::list()]);
    }

    /** POST: delete the backups that are older than "Delete after N days" or beyond "Keep last N" (master password). */
    public function backupPrune(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        $cfg = BackupManager::settings();
        $removed = BackupManager::pruneAll();
        $this->audit($request, 'backup_pruned', "Old backups deleted by the retention plan: $removed file(s) (keep {$cfg['keep_count']} / {$cfg['keep_days']} days).", ['removed' => $removed]);

        return response()->json(['success' => true, 'removed' => $removed, 'backups' => BackupManager::list()]);
    }

    /** POST {company?}: stream the whole database straight to the browser (nothing is kept on the server). */
    public function backupExport(Request $request)
    {
        $this->authorizeTools($request);
        $d = $request->validate(['company' => ['nullable', 'integer']]);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        $company = ! empty($d['company']) ? BackupManager::tenantCompanies()->firstWhere('id', (int) $d['company']) : null;
        if (! empty($d['company']) && ! $company) {
            return response()->json(['success' => false, 'message' => 'That company has no ready database.'], 404);
        }
        $conn = $company ? BackupManager::tenantConnection($company) : DB::connection();
        $name = preg_replace('/[^A-Za-z0-9_]/', '', $conn->getDatabaseName()).'_full_'.now()->format('Ymd_His').'.sql';
        $skip = BackupManager::skipData();
        $this->audit($request, 'database_exported', "Full database export started: {$conn->getDatabaseName()}", ['file' => $name]);

        return response()->streamDownload(function () use ($conn, $skip) {
            @set_time_limit(0);
            DatabaseDumper::dump($conn, function (string $chunk) {
                echo $chunk;
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }, ['skip_data' => $skip]);
        }, $name, ['Content-Type' => 'application/sql; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    // ---- Restore ----

    /** POST {file}: what a restore of this backup would do (nothing changes). */
    public function restoreInspect(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['file' => ['required', 'string', 'max:120']]);
        try {
            $info = DatabaseRestorer::inspect($d['file']);
            $this->audit($request, 'restore_inspected', "Backup checked before a restore: {$d['file']}", ['file' => $d['file']], ActivityLogger::INFO);

            return response()->json(['success' => true, 'info' => $info])->header('Cache-Control', 'no-store');
        } catch (SchemaChangeException $e) {
            $this->audit($request, 'restore_refused', "Restore refused for {$d['file']}: ".$e->getMessage(), ['file' => $d['file']]);

            return $this->fail($e);
        }
    }

    /** POST {file, confirm}: restore a stored backup. Needs the master password and the target database name typed in. */
    public function restoreRun(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['file' => ['required', 'string', 'max:120'], 'confirm' => ['required', 'string', 'max:80']], ['confirm.required' => 'Type the database name to confirm.']);
        try {
            $info = DatabaseRestorer::inspect($d['file']);
        } catch (SchemaChangeException $e) {
            $this->audit($request, 'restore_refused', "Restore refused for {$d['file']}: ".$e->getMessage(), ['file' => $d['file']]);

            return $this->fail($e);
        }
        if (! hash_equals((string) $info['target_database'], trim($d['confirm']))) {
            $this->audit($request, 'restore_refused', "Restore refused for {$d['file']}: the database name typed did not match", ['file' => $d['file'], 'target' => $info['target_database']]);
            return response()->json(['success' => false, 'message' => 'The name you typed is not the database that will be replaced.', 'errors' => ['confirm' => ['The name you typed is not the database that will be replaced.']]], 422);
        }
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        $this->audit($request, 'restore_started', "Database restore started: {$d['file']} -> {$info['target_database']} (app paused for everyone except super admins until it finishes)", ['file' => $d['file'], 'target' => $info['target_database'], 'backup_database' => $info['backup_database']]);
        $request->session()->save(); // do not hold the session lock for the whole restore: the progress poll must get through

        $r = DatabaseRestorer::restore($d['file'], $request->user()?->username);
        if ($r['ok']) {
            $this->audit($request, 'restore_done', "Database restore finished: {$d['file']} -> {$info['target_database']} ({$r['statements']} statements, {$r['seconds']}s). Pre-restore backup: {$r['pre_restore']}", [
                'file' => $d['file'], 'target' => $info['target_database'], 'backup_database' => $info['backup_database'], 'backup_created_at' => $info['created_at'],
                'tables' => $info['tables'], 'rows' => $info['rows'], 'statements' => $r['statements'], 'seconds' => $r['seconds'], 'pre_restore' => $r['pre_restore'],
            ]);
            \App\Support\Realtime::locks();
            \App\Support\Realtime::tables();
        } elseif (empty($r['busy'])) {
            $this->audit($request, 'restore_failed', "Database restore failed: {$d['file']}: {$r['message']}", ['file' => $d['file'], 'pre_restore' => $r['pre_restore'] ?? null], ActivityLogger::ERROR);
        }

        return response()->json(['success' => $r['ok']] + $r, $r['ok'] ? 200 : (! empty($r['busy']) ? 409 : 500));
    }

    /** GET: progress of the running (or last) restore. */
    public function restoreStatus(Request $request): JsonResponse
    {
        $this->authorizeTools($request);

        return response()->json(['progress' => DatabaseRestorer::progress()])->header('Cache-Control', 'no-store');
    }

    // ---- External copies (SFTP / FTP) ----

    /** POST: save the other-server settings (master password). Secrets are write-only. */
    public function remoteSave(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate([
            'enabled' => ['required', 'boolean'], 'driver' => ['required', 'in:sftp,ftp'], 'host' => ['nullable', 'string', 'max:190', 'regex:/^[A-Za-z0-9.\-:\[\]]*$/'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'], 'username' => ['nullable', 'string', 'max:120'], 'root' => ['nullable', 'string', 'max:200'],
            'ssl' => ['nullable', 'boolean'], 'passive' => ['nullable', 'boolean'], 'keep_count' => ['required', 'integer', 'min:0', 'max:365'], 'keep_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'password' => ['nullable', 'string', 'max:500'], 'key' => ['nullable', 'string', 'max:8000'], 'clear_secrets' => ['nullable', 'boolean'],
        ]);
        if ($d['enabled'] && trim((string) ($d['host'] ?? '')) === '') {
            return response()->json(['success' => false, 'message' => 'Enter the host of the other server.', 'errors' => ['host' => ['Enter the host of the other server.']]], 422);
        }
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        BackupRemote::save($d);
        $this->audit($request, 'backup_remote_settings', "External backup copy settings changed ({$d['driver']}, ".($d['enabled'] ? 'on' : 'off').')', ['driver' => $d['driver'], 'enabled' => $d['enabled']], ActivityLogger::INFO);

        return response()->json(['success' => true, 'remote' => BackupRemote::settings()]);
    }

    /** POST: try the saved connection (writes, reads and removes a tiny file). */
    public function remoteTest(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        if (! BackupRemote::enabled() && trim((string) BackupRemote::settings()['host']) === '') {
            return response()->json(['success' => false, 'message' => 'Save the host and login first.'], 422);
        }
        $r = BackupRemote::test();
        $this->audit($request, 'backup_remote_test', 'External backup connection tested: '.($r['ok'] ? 'ok' : 'failed — '.$r['message']), [], $r['ok'] ? ActivityLogger::INFO : ActivityLogger::WARNING);

        return response()->json(['success' => $r['ok'], 'message' => $r['message'], 'ms' => $r['ms']], $r['ok'] ? 200 : 422);
    }

    /** GET: the backups that are on the other server. */
    public function remoteList(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        try {
            return response()->json(['success' => true, 'items' => BackupRemote::list()])->header('Cache-Control', 'no-store');
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Could not read the other server: '.mb_substr($e->getMessage(), 0, 200)], 422);
        }
    }

    /** POST {file}: copy one local backup to the other server now. */
    public function remotePush(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['file' => ['required', 'string', 'max:120']]);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        $r = BackupRemote::push($d['file']);
        $this->audit($request, 'backup_remote_push', ($r['ok'] ? 'Backup copied to the other server: ' : 'Copy to the other server failed: ').$d['file'].($r['ok'] ? '' : ' — '.$r['message']), ['file' => $d['file']], $r['ok'] ? ActivityLogger::INFO : ActivityLogger::WARNING);

        return response()->json(['success' => $r['ok'], 'message' => $r['message'], 'backups' => BackupManager::list()], $r['ok'] ? 200 : 502);
    }

    /** POST {file}: bring a backup from the other server onto this one (then restore it like any other). */
    public function remotePull(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['file' => ['required', 'string', 'max:120']]);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        $r = BackupRemote::pull($d['file']);
        $this->audit($request, 'backup_remote_pull', ($r['ok'] ? 'Backup fetched from the other server: ' : 'Fetch from the other server failed: ').$d['file'].($r['ok'] ? '' : ' — '.$r['message']), ['file' => $d['file']], $r['ok'] ? ActivityLogger::INFO : ActivityLogger::WARNING);

        return response()->json(['success' => $r['ok'], 'message' => $r['message'], 'backups' => BackupManager::list()], $r['ok'] ? 200 : 502);
    }

    /** POST {file}: delete a backup on the other server. */
    public function remoteDelete(Request $request): JsonResponse
    {
        $this->authorizeTools($request);
        $d = $request->validate(['file' => ['required', 'string', 'max:120']]);
        if ($denied = $this->pin($request, __FUNCTION__)) {
            return $denied;
        }
        $ok = BackupRemote::delete($d['file']);
        $this->audit($request, 'backup_remote_delete', ($ok ? 'Backup deleted on the other server: ' : 'Delete on the other server failed: ').$d['file'], ['file' => $d['file']]);

        return response()->json(['success' => $ok, 'message' => $ok ? 'Deleted.' : 'Could not delete it on the other server.'], $ok ? 200 : 502);
    }
}
