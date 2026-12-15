<?php

namespace Modules\Settings\Services;

use App\Support\ColumnCrypt;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Core\Support\CompanyDB;
use Modules\Core\Tenancy\TenantManager;
use Modules\Settings\Models\CrudWidget;

/**
 * Generic list / create / update / delete for one saved CRUD widget.
 *
 * Trust model: the table must be on SchemaInspector::allowedTables() (checked by SchemaInspector::table()), and
 * every column name that reaches SQL comes from the widget's saved config, which CrudSchemaMapper::sanitize()
 * already matched against the real table. Request input only ever supplies values, never identifiers
 * (sort and filter names are looked up in the config first).
 */
class CrudRuntime
{
    public const MAX_BULK = 200;

    private const SCHEMA_TTL = 300;

    private array $schema;

    private ?array $sync = null;

    private bool $readOnly = false;

    /** @var array<string,?array> checked linked-table settings, per request */
    private array $refMemo = [];

    private array $cfg;

    private string $table;

    private string $pk;

    public function __construct(private CrudWidget $widget)
    {
        $this->table = $widget->table_name;
        abort_if(in_array($this->table, CrudSchemaMapper::BLOCKED_TABLES, true), 403, 'This table cannot be used in Data Studio.');
        // The table shape is read from information_schema; keep it for a few minutes (flushed when a screen is saved / deleted).
        $this->schema = Cache::remember(self::schemaKey($this->table), self::SCHEMA_TTL, fn () => SchemaInspector::table($this->table, true));
        // Tables outside the schema whitelist (users, roles, companies, menus...) can be looked at, never changed.
        $this->readOnly = ! in_array($this->table, SchemaInspector::allowedTables(), true);
        $this->cfg = $widget->config;
        // A screen saved before linked tables existed has no `ref` on its columns: detect them now (re-saving the screen in
        // the builder makes it permanent, and lets an admin unlink or change one).
        if (collect($this->cfg['columns'] ?? [])->contains(fn ($c) => ! array_key_exists('ref', $c))) {
            $refs = Cache::remember(self::schemaKey($this->table).':refs', self::SCHEMA_TTL, fn () => CrudSchemaMapper::guessRefs($this->table, $this->schema));
            foreach ($this->cfg['columns'] as &$c) {
                if (! array_key_exists('ref', $c)) {
                    $c['ref'] = $refs[$c['name']] ?? null;
                }
            }
            unset($c);
        }
        $pk = (string) $widget->primary_key;
        $this->pk = isset($this->schema['columns'][$pk]) ? $pk : CrudSchemaMapper::primaryKey($this->schema['indexes'], $this->schema['columns']);
    }

    private static function schemaKey(string $table): string
    {
        return 'datastudio:schema:'.(TenantManager::connectionName() ?? 'default').':'.$table;
    }

    public static function forgetSchema(string $table): void
    {
        Cache::forget(self::schemaKey($table));
    }

    /**
     * Sync switches as the screen may use them now: what the widget has saved AND what Settings allow (DataStudioSyncGate).
     * A saved switch that Settings block is not lost: it comes back as `paused` with the reason.
     *
     * @return array{erply_pull:array,shopify_push:array}
     */
    public function sync(): array
    {
        if ($this->sync !== null) {
            return $this->sync;
        }
        $saved = $this->cfg['sync'] ?? [];
        $out = [];
        foreach (['erply_pull' => 'pull', 'shopify_push' => 'push'] as $key => $cap) {
            $on = (bool) ($saved[$key]['enabled'] ?? false);
            // Settings are only looked at for a switch that is on: a plain screen never touches them.
            $gate = $on ? DataStudioSyncGate::for($this->table, $this->schema['columns'])[$cap] : null;
            $out[$key] = [
                'enabled' => $on && $gate['available'],
                'entity' => $saved[$key]['entity'] ?? null,
                'paused' => $on && ! $gate['available'] ? $gate['reason'] : null,
            ];
        }

        return $this->sync = $out;
    }

    /** Server-side check before a sync action ('pull' | 'push'). */
    public function assertSync(string $cap): void
    {
        DataStudioSyncGate::assert($this->table, $this->schema['columns'], $cap);
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function pk(): string
    {
        return $this->pk;
    }

    public function table(): string
    {
        return $this->table;
    }

    public function hasColumn(string $c): bool
    {
        return isset($this->schema['columns'][$c]);
    }

    private function query(): Builder
    {
        $q = $this->hasColumn('company_id')
            ? CompanyDB::table($this->table)
            : DB::connection($this->readOnly ? TenantManager::centralName() : TenantManager::connectionName())->table($this->table);
        if ($this->hasColumn('deleted_at')) {
            $q->whereNull($this->table.'.deleted_at');
        }

        return $q;
    }

    /** @return array<string,array> config columns by name */
    private function cols(): array
    {
        $out = [];
        foreach ($this->cfg['columns'] ?? [] as $c) {
            $out[$c['name']] = $c;
        }

        return $out;
    }

    /** The rules in force: none while the screen's "Apply conditions" switch is off (the saved rules are kept). */
    private function conditions(): array
    {
        return ($this->cfg['conditions_enabled'] ?? true) ? ($this->cfg['conditions'] ?? []) : [];
    }

    /** What the page needs to draw itself (config minus nothing secret: only whitelisted columns are in it). */
    public function definition(): array
    {
        return [
            'slug' => $this->widget->slug, 'title' => $this->widget->title, 'pk' => $this->pk,
            'columns' => array_map(fn ($c) => ColumnCrypt::isEncrypted($this->table, $c['name']) ? ['filterable' => false, 'encrypted' => true] + $c : $c, $this->cfg['columns'] ?? []), 'read_only' => $this->readOnly,
            'actions' => $this->readOnly ? ['create' => false, 'edit' => false, 'delete' => false] : ($this->cfg['actions'] ?? []),
            'status' => $this->cfg['status'] ?? null, 'conditions' => $this->conditions(),
            'form' => ($this->cfg['form'] ?? []) + ['add' => 'modal', 'edit' => 'modal'],
            'view' => $this->cfg['view'] ?? 'modal',
            'bulk_delete' => $this->bulkDeleteOn(),
            'counts' => ($this->cfg['counts'] ?? []) + ['show' => true, 'items' => [], 'custom' => [], 'icons' => []],
            'live' => ($this->cfg['live'] ?? []) + ['counts' => true, 'list' => true],
            'toggles' => $this->readOnly || ! ($this->cfg['actions']['edit'] ?? false) ? [] : array_values($this->cfg['toggles'] ?? []),
            'sync' => $this->sync(), 'per_page' => $this->widget->per_page,
        ];
    }

    /** @return array{rows:list<array>,total:int,page:int,per_page:int,last_page:int} */
    public function paginate(?string $search, ?string $sort, string $dir, ?string $status, int $page, array $filters = [], ?int $perPageOverride = null, ?string $countKey = null): array
    {
        $cols = $this->cols();
        $list = array_values(array_filter($cols, fn ($c) => $c['show_in_list']));
        $select = array_values(array_unique(array_merge([$this->pk], array_column($list, 'name'), $this->conditionColumns(), $this->syncColumns())));

        $q = $this->query();
        CrudConditionEvaluator::applyToQuery($q, $this->conditions());
        // The user's own column filters (only columns the screen marks as filterable are read).
        // Encrypted columns cannot be filtered by range / contains (only by the search box, which uses the hash).
        CrudFilter::apply($q, $this->table, array_values(array_map(fn ($c) => ColumnCrypt::isEncrypted($this->table, $c['name']) ? ['filterable' => false] + $c : $c, $cols)), $filters);

        $search = trim((string) $search);
        if ($search !== '') {
            $searchable = array_column(array_filter($cols, fn ($c) => $c['searchable']), 'name');
            if ($searchable) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function ($w) use ($searchable, $like, $search) {
                    foreach ($searchable as $c) {
                        if (ColumnCrypt::isEncrypted($this->table, $c)) {
                            // No LIKE on ciphertext: the typed text is hashed and compared with the indexed hash column.
                            $hit = ColumnCrypt::searchHash($this->table, $c, $search);
                            if ($hit && $this->hasColumn($hit[0])) {
                                $w->orWhere($this->table.'.'.$hit[0], $hit[1]);
                            }

                            continue;
                        }
                        $w->orWhere($this->table.'.'.$c, 'like', $like);
                    }
                });
            }
        }
        $sc = $this->cfg['status']['column'] ?? null;
        if ($status !== null && $status !== '' && $sc) {
            $q->where($this->table.'.'.$sc, $status);
        }
        if ($countKey !== null && $countKey !== '' && ($cc = $this->customCount($countKey))) {
            $this->applyCustom($q, $cc);
        }

        $total = (clone $q)->count();
        $perPage = max(5, min(100, $perPageOverride ?: (int) $this->widget->per_page)); // the viewer's own page size wins over the screen's default
        $sortCol = ($sort && isset($cols[$sort]) && $cols[$sort]['show_in_list'] && ($cols[$sort]['sortable'] ?? true) && ! ColumnCrypt::isEncrypted($this->table, $sort)) ? $sort : $this->pk;
        $rows = $q->orderBy($this->table.'.'.$sortCol, strtolower($dir) === 'asc' ? 'asc' : 'desc')
            ->forPage(max(1, $page), $perPage)->get(array_map(fn ($c) => $this->table.'.'.$c, $select));

        $out = [];
        foreach ($rows as $r) {
            $row = ColumnCrypt::decryptRow($this->table, (array) $r);
            $out[] = ['id' => $row[$this->pk], 'data' => $this->trim($row, $list), 'can' => $this->can($row)];
        }
        $out = $this->withLabels($out, $list);

        return ['rows' => $out, 'total' => $total, 'page' => max(1, $page), 'per_page' => $perPage, 'last_page' => max(1, (int) ceil($total / $perPage))];
    }

    /** Counts per status value (the filter chips). @return array<string,int> */
    public function statusCounts(): array
    {
        $sc = $this->cfg['status']['column'] ?? null;
        if (! $sc) {
            return [];
        }
        $q = $this->query();
        CrudConditionEvaluator::applyToQuery($q, $this->conditions());

        return $q->selectRaw('`'.$sc.'` as v, count(*) as n')->groupBy($sc)->pluck('n', 'v')->map(fn ($n) => (int) $n)->all();
    }

    /** The custom count card with this key ("c_<id>"), or null. */
    private function customCount(string $key): ?array
    {
        foreach ((array) ($this->cfg['counts']['custom'] ?? []) as $c) {
            if ('c_'.($c['id'] ?? '') === $key) {
                return $c;
            }
        }

        return null;
    }

    private function applyCustom($q, array $c): void
    {
        CrudConditionEvaluator::applyToQuery($q, [['scope' => 'list_filter', 'target' => '', 'logic' => $c['logic'] ?? 'AND', 'rules' => $c['rules'] ?? []]]);
    }

    /** Number of rows per custom count card (the screen's own rules apply first). @return array<string,int> */
    public function customCounts(): array
    {
        $out = [];
        foreach ((array) ($this->cfg['counts']['custom'] ?? []) as $c) {
            $q = $this->query();
            CrudConditionEvaluator::applyToQuery($q, $this->conditions());
            $this->applyCustom($q, $c);
            $out['c_'.$c['id']] = (int) $q->count();
        }

        return $out;
    }

    /** The screen's Analytics settings (default: off). */
    public function analytics(): array
    {
        return (array) ($this->cfg['analytics'] ?? []) + CrudSchemaMapper::ANALYTICS_DEFAULT;
    }

    /** Readable label of a stored value of a column (select option, Yes/No, status label). */
    private function valueLabel(string $col, $v): string
    {
        $c = $this->cols()[$col] ?? [];
        if (($this->cfg['status']['column'] ?? null) === $col) {
            foreach ((array) ($this->cfg['status']['values'] ?? []) as $sv) {
                if ((string) $sv['value'] === (string) $v) {
                    return (string) ($sv['label'] ?? $v);
                }
            }
        }
        if (($c['field_type'] ?? '') === 'switch') {
            return (int) $v ? 'Yes' : 'No';
        }
        foreach ((array) ($c['options'] ?? []) as $o) {
            if ((string) ($o['value'] ?? '') === (string) $v) {
                return (string) ($o['label'] ?? $v);
            }
        }

        return $v === null || $v === '' ? '(empty)' : (string) $v;
    }

    /**
     * The numbers behind this screen's Analytics report, from the columns the screen chose (config.analytics).
     * Same rules as the list: company / tenant scoped, the screen's own "only show rows" conditions applied, only
     * configured columns read. $filters = column => value, honoured only for configured filter columns.
     *
     * @param  array<string,string|list<string>>  $filters
     */
    public function report(\Carbon\Carbon $from, \Carbon\Carbon $to, array $filters = []): array
    {
        $a = $this->analytics();
        $bl = (array) $a['blocks'] + ['count' => true, 'chart' => true, 'table' => true];
        $date = $a['date'] ?: null;
        $base = function (?\Carbon\Carbon $f = null, ?\Carbon\Carbon $t = null) use ($a, $date, $filters) {
            $q = $this->query();
            CrudConditionEvaluator::applyToQuery($q, $this->conditions());
            foreach ((array) $a['filters'] as $col) {
                // several values per filter: the row matches any of them
                $vals = array_values(array_filter((array) ($filters[$col] ?? []), fn ($x) => is_scalar($x) && (string) $x !== ''));
                if ($vals) {
                    $q->whereIn($this->table.'.'.$col, $vals);
                }
            }
            if ($date && $f && $t) {
                $q->whereBetween($this->table.'.'.$date, [$f->toDateTimeString(), $t->toDateTimeString()]);
            }

            return $q;
        };
        $wrap = fn ($q, string $col) => $q->getGrammar()->wrap($this->table.'.'.$col);

        $q = $base($from, $to);
        $total = (int) (clone $q)->count();
        $sums = [];
        if ($bl['count'] && $a['sum']) {
            $sel = implode(', ', array_map(fn ($c, $i) => 'COALESCE(SUM('.$wrap($q, $c).'), 0) as s'.$i, $a['sum'], array_keys($a['sum'])));
            $row = (array) (clone $q)->selectRaw($sel)->first();
            foreach ($a['sum'] as $i => $c) {
                $sums[] = ['column' => $c, 'label' => $this->cols()[$c]['label'] ?? $c, 'value' => round((float) ($row['s'.$i] ?? 0), 2)];
            }
        }

        $previous = null;
        $trend = null;
        if ($date && $bl['count']) {
            $len = $from->diffInSeconds($to);
            $previous = (int) $base($from->copy()->subSeconds($len + 1), $from->copy()->subSecond())->count();
        }
        if ($date && $bl['chart']) {
            $hourly = $from->diffInHours($to) <= 48;
            $bucket = $hourly ? "DATE_FORMAT(".$wrap($q, $date).", '%Y-%m-%d %H:00:00')" : 'DATE('.$wrap($q, $date).')';
            $rows = (clone $q)->selectRaw("{$bucket} as b, count(*) as n")->groupBy('b')->pluck('n', 'b');
            $points = [];
            $cursor = $hourly ? $from->copy()->startOfHour() : $from->copy()->startOfDay();
            $guard = 0;
            while ($cursor->lte($to) && $guard++ < 400) {
                $key = $hourly ? $cursor->format('Y-m-d H:00:00') : $cursor->toDateString();
                $points[] = ['label' => $hourly ? $cursor->format('H:i') : $cursor->format('j M'), 'title' => $hourly ? $cursor->format('D j M, H:00') : $cursor->format('D j M'), 'n' => (int) ($rows[$key] ?? 0)];
                $hourly ? $cursor->addHour() : $cursor->addDay();
            }
            $trend = ['hourly' => $hourly, 'points' => $points];
        }

        $groups = [];
        foreach ($bl['chart'] ? $a['group'] : [] as $col) {
            $g = (clone $q)->selectRaw($wrap($q, $col).' as v, count(*) as n')->groupBy('v')->orderByDesc('n')->limit(10)->get();
            $groups[] = [
                'column' => $col, 'label' => $this->cols()[$col]['label'] ?? $col,
                'items' => $g->map(fn ($r) => ['value' => $r->v, 'label' => $this->valueLabel($col, $r->v), 'n' => (int) $r->n])->all(),
            ];
        }

        // Filter dropdowns: always from the screen's own (condition-limited) rows, ignoring the other filters.
        $options = [];
        foreach ($a['filters'] as $col) {
            $cq = $this->query();
            CrudConditionEvaluator::applyToQuery($cq, $this->conditions());
            $vals = $cq->whereNotNull($this->table.'.'.$col)->distinct()->orderBy($this->table.'.'.$col)->limit(40)->pluck($this->table.'.'.$col);
            $options[] = [
                'column' => $col, 'label' => $this->cols()[$col]['label'] ?? $col,
                'values' => $vals->filter(fn ($v) => $v !== '' && mb_strlen((string) $v) <= 100)->map(fn ($v) => ['value' => (string) $v, 'label' => $this->valueLabel($col, $v)])->values()->all(),
            ];
        }

        // The newest rows of the period (by the date column, else by id), only the columns the screen chose.
        $tableCols = [];
        $tableRows = [];
        $pickCols = array_values(array_filter((array) $a['columns'], fn ($c) => $this->hasColumn($c) && ! ColumnCrypt::isEncrypted($this->table, $c)));
        if ($bl['table'] && $pickCols) {
            $status = $this->cfg['status']['column'] ?? null;
            $tableCols = array_map(fn ($c) => ['name' => $c, 'label' => $this->cols()[$c]['label'] ?? $c], $pickCols);
            $order = $date ?: $this->pk;
            $tableRows = (clone $q)->orderByDesc($this->table.'.'.$order)->limit((int) $a['rows'])->get(array_map(fn ($c) => $this->table.'.'.$c, $pickCols))
                ->map(function ($r) use ($pickCols, $status) {
                    $row = [];
                    foreach ($pickCols as $c) {
                        $v = $r->{$c} ?? null;
                        $type = $this->cols()[$c]['field_type'] ?? 'text';
                        if ($v !== null && ($c === $status || in_array($type, ['select', 'switch'], true))) {
                            $v = $this->valueLabel($c, $v);
                        } elseif (is_string($v) && ! mb_check_encoding($v, 'UTF-8')) {
                            $v = '(binary)';
                        } elseif (is_string($v) && mb_strlen($v) > 120) {
                            $v = mb_substr($v, 0, 120).'…';
                        }
                        $row[$c] = $v;
                    }

                    return $row;
                })->all();
        }

        return ['total' => $total, 'previous' => $previous, 'sums' => $sums, 'trend' => $trend, 'groups' => $groups, 'filters' => $options, 'has_date' => (bool) $date, 'blocks' => $bl, 'style' => $a['style'], 'table' => ['columns' => $tableCols, 'rows' => $tableRows]];
    }

    /**
     * What a Dashboard widget may use from this screen (its Analytics settings): date column, filters, columns,
     * group-bys and sum columns. Encrypted columns are never offered.
     *
     * @return array<string,mixed>
     */
    public function widgetSource(): array
    {
        $a = $this->analytics();
        $ok = fn ($c) => $this->hasColumn($c) && ! ColumnCrypt::isEncrypted($this->table, $c);
        $lab = fn ($c) => $this->cols()[$c]['label'] ?? $c;
        $date = $a['date'] && $ok($a['date']) ? $a['date'] : null;
        $cols = array_values(array_filter((array) $a['columns'], $ok));
        if (! $cols) {
            $cols = array_slice(array_values(array_filter(array_keys($this->cols()), $ok)), 0, 4);
        }
        $group = [];
        foreach (array_filter((array) $a['group'], $ok) as $c) {
            $group[$c] = $lab($c);
        }
        if ($date) {
            $group = ['day' => 'Day'] + $group;
        }
        $sums = [];
        foreach (array_filter((array) $a['sum'], $ok) as $c) {
            $sums[$c] = $lab($c);
        }

        return [
            'label' => ((string) $a['label'] ?: $this->widget->title).' (Data Studio)',
            'table' => $this->table, 'mode' => false, 'time' => $date, 'crud' => $this->widget->slug, 'multi' => true,
            'blocks' => (array) $a['blocks'] + ['count' => true, 'chart' => true, 'table' => true], 'style' => $a['style'], 'rows' => (int) $a['rows'],
            'sum' => $sums ? reset($sums) : null, 'sums' => $sums,
            'filters' => collect(array_filter((array) $a['filters'], $ok))->mapWithKeys(fn ($c) => [$c => ['label' => $lab($c), 'values' => null]])->all(),
            'columns' => collect($cols)->mapWithKeys(fn ($c) => [$c => $lab($c)])->all(),
            'group_by' => $group,
        ];
    }

    /** Distinct values (value + readable label) of a filter column, from the rows this screen can see. */
    public function widgetFilterOptions(string $col): array
    {
        if (! in_array($col, (array) $this->analytics()['filters'], true) || ! $this->hasColumn($col) || ColumnCrypt::isEncrypted($this->table, $col)) {
            return [];
        }
        $q = $this->query();
        CrudConditionEvaluator::applyToQuery($q, $this->conditions());

        return $q->whereNotNull($this->table.'.'.$col)->distinct()->orderBy($this->table.'.'.$col)->limit(40)->pluck($this->table.'.'.$col)
            ->filter(fn ($v) => $v !== '' && mb_strlen((string) $v) <= 60)
            ->map(fn ($v) => ['value' => (string) $v, 'label' => $this->valueLabel($col, $v)])->values()->all();
    }

    /**
     * Data for a Dashboard widget definition (type count | table | chart) built on this screen: same scope, screen
     * conditions and column whitelist as the Analytics report.
     *
     * @return array<string,mixed> {value} | {columns, rows} | {items}
     */
    public function widgetData(array $d): array
    {
        $src = $this->widgetSource();
        $date = $src['time'];
        $window = $date ? (int) ($d['window'] ?? 0) : 0;
        $q = $this->query();
        CrudConditionEvaluator::applyToQuery($q, $this->conditions());
        foreach ((array) ($d['filters'] ?? []) as $col => $vals) {
            $vals = array_values(array_filter((array) $vals, fn ($x) => is_scalar($x) && (string) $x !== ''));
            if ($vals && isset($src['filters'][$col])) {
                $q->whereIn($this->table.'.'.$col, $vals);
            }
        }
        if ($window > 0) {
            $q->where($this->table.'.'.$date, '>=', now()->subDays($window - 1)->startOfDay());
        }
        $sumCol = ($d['aggregate'] ?? 'count') === 'sum' ? (isset($src['sums'][$d['sum_column'] ?? '']) ? $d['sum_column'] : array_key_first($src['sums'])) : null;
        $wrap = fn (string $c) => $q->getGrammar()->wrap($this->table.'.'.$c);

        if ($d['type'] === 'count') {
            return ['value' => $sumCol ? round((float) (clone $q)->sum($this->table.'.'.$sumCol), 2) : (int) $q->count()];
        }

        if ($d['type'] === 'table') {
            $pick = array_values(array_filter((array) ($d['columns'] ?? []), fn ($c) => isset($src['columns'][$c]))) ?: array_slice(array_keys($src['columns']), 0, 4);
            $status = $this->cfg['status']['column'] ?? null;
            $rows = $q->orderByDesc($this->table.'.'.($date ?: $this->pk))->limit(max(1, min(20, (int) ($d['limit'] ?? 8))))
                ->get(array_map(fn ($c) => $this->table.'.'.$c, $pick))
                ->map(function ($r) use ($pick, $status) {
                    $row = [];
                    foreach ($pick as $c) {
                        $v = $r->{$c} ?? null;
                        $type = $this->cols()[$c]['field_type'] ?? 'text';
                        if ($v !== null && ($c === $status || in_array($type, ['select', 'switch'], true))) {
                            $v = $this->valueLabel($c, $v);
                        } elseif (is_string($v) && ! mb_check_encoding($v, 'UTF-8')) {
                            $v = '(binary)';
                        } elseif (is_string($v) && mb_strlen($v) > 80) {
                            $v = mb_substr($v, 0, 77).'...';
                        }
                        $row[$c] = $v;
                    }

                    return $row;
                })->all();

            return ['columns' => collect($pick)->map(fn ($c) => ['key' => $c, 'label' => $src['columns'][$c]])->all(), 'rows' => $rows];
        }

        // chart
        $group = $d['group_by'] ?? null;
        abort_unless($group && isset($src['group_by'][$group]), 422);
        $value = $sumCol ? 'COALESCE(SUM('.$wrap($sumCol).'), 0)' : 'COUNT(*)';
        if ($group === 'day') {
            $rows = (clone $q)->selectRaw('DATE('.$wrap($date).") as k, {$value} as v")->groupBy('k')->pluck('v', 'k');
            $days = $window > 0 ? $window : 14;
            $items = collect(range($days - 1, 0))->map(function ($ago) use ($rows) {
                $day = now()->subDays($ago);

                return ['label' => $day->format('D j'), 'value' => (int) round((float) ($rows[$day->toDateString()] ?? 0))];
            })->all();
        } else {
            $items = $q->selectRaw($wrap($group)." as k, {$value} as v")->groupBy('k')->orderByDesc('v')->limit(12)->get()
                ->map(fn ($r) => ['label' => $this->valueLabel($group, $r->k), 'value' => (int) round((float) $r->v)])->all();
        }

        return ['items' => $items];
    }

    /** All rows the screen can see (its "only show rows" rules applied), ignoring search and filters: the Total card. */
    public function totalAll(): int
    {
        $q = $this->query();
        CrudConditionEvaluator::applyToQuery($q, $this->conditions());

        return (int) $q->count();
    }

    /** One row by id. A row the list hides (the screen's "only show rows" rules) cannot be reached by id either. */
    public function find(int|string $id): ?array
    {
        $q = $this->query();
        CrudConditionEvaluator::applyToQuery($q, $this->conditions());
        $row = $q->where($this->table.'.'.$this->pk, $id)->first();

        return $row ? ColumnCrypt::decryptRow($this->table, (array) $row) : null;
    }

    /**
     * Everything about one row for the details view: every configured column, in column order.
     *
     * @return array{id:int|string,fields:list<array>,can:array}
     */
    public function details(int|string $id): array
    {
        abort_if(($this->cfg['view'] ?? 'modal') === 'off', 404);
        $row = $this->find($id);
        abort_unless($row, 404);

        $fields = [];
        foreach ($this->cfg['columns'] ?? [] as $c) {
            $v = $row[$c['name']] ?? null;
            $fields[] = [
                'name' => $c['name'], 'label' => $c['label'], 'field_type' => $c['field_type'], 'options' => $c['options'] ?? [],
                'value' => is_string($v) && mb_strlen($v) > 20000 ? mb_substr($v, 0, 20000).'…' : $v,
            ];
            if (! empty($c['ref']) && $v !== null && $v !== '') {
                $fields[array_key_last($fields)]['label_text'] = $this->labelsFor($c['ref'], [$v])[(string) $v] ?? null;
            }
        }

        return ['id' => $id, 'fields' => $fields, 'can' => $this->can($row)];
    }

    /** Row ready for the edit form: only the editable columns (+ the ones conditions look at). */
    public function formRow(int|string $id): ?array
    {
        $row = $this->find($id);
        if (! $row) {
            return null;
        }
        abort_unless($this->can($row)['edit'], 403, 'This record cannot be edited.');
        $out = [];
        foreach ($this->cols() as $c) {
            if (CrudSchemaMapper::inForm($c, 'edit') || in_array($c['name'], $this->conditionColumns(), true)) {
                $out[$c['name']] = $row[$c['name']] ?? null;
            }
        }

        return $out;
    }

    public function create(array $input): array
    {
        abort_if($this->readOnly, 403, 'This is a read-only system table.');
        abort_unless($this->cfg['actions']['create'] ?? false, 403, 'Adding records is switched off for this widget.');
        $data = $this->clean($input, null);
        if (! $data) {
            throw ValidationException::withMessages(['form' => 'Nothing to save.']);
        }
        if ($this->hasColumn('created_at')) {
            $data['created_at'] = now();
        }
        if ($this->hasColumn('updated_at')) {
            $data['updated_at'] = now();
        }
        if ($this->hasColumn('company_id')) {
            $data = CompanyDB::withCompany($data);
        }
        $conn = DB::connection(TenantManager::connectionName());
        $id = $conn->table($this->table)->insertGetId(ColumnCrypt::encryptForWrite($conn, $this->table, $data));

        return ['id' => $id, 'data' => $data];
    }

    public function update(int|string $id, array $input): array
    {
        abort_if($this->readOnly, 403, 'This is a read-only system table.');
        abort_unless($this->cfg['actions']['edit'] ?? false, 403, 'Editing records is switched off for this widget.');
        $row = $this->find($id);
        abort_unless($row, 404);
        abort_unless($this->can($row)['edit'], 403, 'This record cannot be edited.');
        $data = $this->clean($input, $row);
        if ($data) {
            if ($this->hasColumn('updated_at')) {
                $data['updated_at'] = now();
            }
            $this->query()->where($this->table.'.'.$this->pk, $id)->update(ColumnCrypt::encryptForWrite(DB::connection(TenantManager::connectionName()), $this->table, $data));
        }

        return ['id' => $id, 'data' => $data];
    }

    public function delete(int|string $id): void
    {
        abort_if($this->readOnly, 403, 'This is a read-only system table.');
        abort_unless($this->cfg['actions']['delete'] ?? false, 403, 'Deleting records is switched off for this widget.');
        $row = $this->find($id);
        abort_unless($row, 404);
        abort_unless($this->can($row)['delete'], 403, 'This record cannot be deleted.');
        $q = $this->query()->where($this->table.'.'.$this->pk, $id);
        $this->hasColumn('deleted_at') ? $q->update(['deleted_at' => now()]) : $q->delete();
    }

    /** Is deleting several selected rows at once switched on (needs "Allow delete" too, never on a view-only table)? */
    public function bulkDeleteOn(): bool
    {
        return ! $this->readOnly && ($this->cfg['actions']['delete'] ?? false) && ($this->cfg['bulk_delete'] ?? false);
    }

    /**
     * Delete the selected rows (at most MAX_BULK). A row whose "delete" row-rule does not pass, or that the list hides,
     * is skipped, not deleted. Soft delete when the table has deleted_at.
     *
     * @return array{deleted:int,skipped:int}
     */
    public function bulkDelete(array $ids): array
    {
        abort_if($this->readOnly, 403, 'This is a read-only system table.');
        abort_unless($this->bulkDeleteOn(), 403, 'Bulk delete is switched off for this screen.');

        $ids = array_slice(array_values(array_unique($ids)), 0, self::MAX_BULK);
        $q = $this->query();
        CrudConditionEvaluator::applyToQuery($q, $this->conditions());
        $allowed = [];
        foreach ($q->whereIn($this->table.'.'.$this->pk, $ids)->get() as $r) {
            $r = (array) $r;
            if ($this->can($r)['delete']) {
                $allowed[] = $r[$this->pk];
            }
        }
        if ($allowed) {
            $d = $this->query()->whereIn($this->table.'.'.$this->pk, $allowed);
            $this->hasColumn('deleted_at') ? $d->update(['deleted_at' => now()]) : $d->delete();
        }

        return ['deleted' => count($allowed), 'skipped' => count($ids) - count($allowed)];
    }

    /** @return array{changed:int,skipped:int} rows blocked by the edit condition are skipped */
    public function bulkStatus(array $ids, string $value): array
    {
        $st = $this->cfg['status'] ?? null;
        abort_if($this->readOnly, 403, 'This is a read-only system table.');
        abort_unless($st && ($st['bulk_change'] ?? false), 403, 'Status change is not enabled for this widget.');
        abort_unless(in_array($value, array_column($st['values'], 'value'), true), 422, 'Unknown status value.');
        abort_unless($this->cfg['actions']['edit'] ?? false, 403, 'Editing records is switched off for this widget.');

        $ids = array_slice(array_values(array_unique($ids)), 0, self::MAX_BULK);
        $allowed = [];
        foreach ($this->query()->whereIn($this->table.'.'.$this->pk, $ids)->get() as $r) {
            $r = (array) $r;
            if ($this->can($r)['edit']) {
                $allowed[] = $r[$this->pk];
            }
        }
        $set = [$st['column'] => $value];
        // Sync-status columns are written without touching updated_at (it is the "changed in Erply" signal, see BasePush).
        if ($this->hasColumn('updated_at') && ! str_contains($st['column'], 'sync')) {
            $set['updated_at'] = now();
        }
        if ($allowed) {
            $this->query()->whereIn($this->table.'.'.$this->pk, $allowed)->update($set);
        }

        return ['changed' => count($allowed), 'skipped' => count($ids) - count($allowed)];
    }

    /**
     * One-click update of a single column from the list: flips a Yes/No column, or sets a status value.
     * Same rules as editing: the column must be a configured toggle, the screen editable, and the row's edit condition passing.
     *
     * @return array{id:int|string,column:string,value:mixed}
     */
    public function toggle(int|string $id, string $column, mixed $value = null): array
    {
        abort_if($this->readOnly, 403, 'This is a read-only system table.');
        abort_unless($this->cfg['actions']['edit'] ?? false, 403, 'Editing records is switched off for this widget.');
        $col = $this->cols()[$column] ?? null;
        abort_unless($col && in_array($column, $this->cfg['toggles'] ?? [], true) && ! $col['readonly'], 403, 'This column has no quick toggle.');

        $row = $this->find($id);
        abort_unless($row, 404);
        abort_unless($this->can($row)['edit'], 403, 'This record cannot be edited.');

        $st = $this->cfg['status'] ?? null;
        if ($st && $st['column'] === $column) {
            abort_unless(is_scalar($value) && in_array((string) $value, array_column($st['values'], 'value'), true), 422, 'Unknown status value.');
            $new = (string) $value;
        } elseif ($col['field_type'] === 'switch') {
            $new = (int) ((int) ($row[$column] ?? 0) === 0);
        } else {
            abort(422, 'This column cannot be toggled.');
        }

        $set = [$column => $new];
        // Sync-status columns are written without touching updated_at (it is the "changed in Erply" signal, see BasePush).
        if ($this->hasColumn('updated_at') && ! str_contains($column, 'sync')) {
            $set['updated_at'] = now();
        }
        $this->query()->where($this->table.'.'.$this->pk, $id)->update($set);

        return ['id' => $id, 'column' => $column, 'value' => $new];
    }

    /** Which row actions are open for this row: the widget switch AND the row_action conditions. */
    public function can(array $row): array
    {
        if ($this->readOnly) {
            return ['edit' => false, 'delete' => false, 'push' => false, 'pull' => false];
        }
        $a = $this->cfg['actions'] ?? [];
        $sync = $this->sync();
        $ev = fn (string $t) => CrudConditionEvaluator::passes($this->conditions(), 'row_action', $t, $row);

        return [
            'edit' => (bool) ($a['edit'] ?? false) && $ev('edit'),
            'delete' => (bool) ($a['delete'] ?? false) && $ev('delete'),
            'push' => (bool) ($sync['shopify_push']['enabled'] ?? false) && $ev('push'),
            'pull' => (bool) ($sync['erply_pull']['enabled'] ?? false) && $ev('pull'),
        ];
    }

    /** Validate + cast the form input into a column => value array (only writable, visible columns). */
    public function clean(array $input, ?array $existing): array
    {
        $merged = array_merge($existing ?? [], $input);
        $rules = [];
        $writable = [];
        $mode = $existing === null ? 'add' : 'edit'; // a column may be in the Add form, the Edit form or both
        foreach ($this->cols() as $name => $c) {
            if (! CrudSchemaMapper::inForm($c, $mode) || $c['readonly'] || $name === $this->pk || in_array($name, CrudSchemaMapper::AUTO_COLUMNS, true)) {
                continue;
            }
            if (! CrudConditionEvaluator::passes($this->conditions(), 'field_visible', $name, $merged)) {
                continue;
            }
            $writable[] = $name;
            $hasValidation = CrudConditionEvaluator::forScope($this->conditions(), 'validation', $name) !== [];
            $required = $c['required'] || ($hasValidation && CrudConditionEvaluator::passes($this->conditions(), 'validation', $name, $merged));
            $rules[$name] = $this->rulesFor($c, $required, $existing !== null && ! array_key_exists($name, $input));
        }

        $v = Validator::make($input, $rules);
        $v->setAttributeNames(array_column($this->cols(), 'label', 'name'));
        $valid = $v->validate();

        $data = [];
        foreach ($writable as $name) {
            if (! array_key_exists($name, $input)) {
                continue;
            }
            $data[$name] = $this->cast($this->cols()[$name], $valid[$name] ?? null);
        }

        return $data;
    }

    private function rulesFor(array $c, bool $required, bool $absentOk): array
    {
        $r = [$required && ! $absentOk ? 'required' : 'nullable'];
        if (! empty($c['ref'])) {
            // A linked column only accepts an id that exists in the linked table.
            $ref = $c['ref'];
            $r[] = fn ($a, $v, $fail) => ($v === null || $v === '' || $this->labelsFor($ref, [$v]) !== []) ? null : $fail('The selected :attribute does not exist.');

            return $r;
        }
        $dbType = $this->schema['columns'][$c['name']]['type'] ?? '';
        switch ($c['field_type']) {
            case 'number':
                $r[] = 'numeric';
                break;
            case 'switch':
                $r[] = 'boolean';
                break;
            case 'date':
                $r[] = 'date';
                break;
            case 'datetime':
                $r[] = 'date';
                break;
            case 'select':
                if ($c['options']) {
                    $r[] = 'in:'.implode(',', array_map(fn ($o) => str_replace(',', '', $o['value']), $c['options']));
                }
                break;
            case 'json':
                $r[] = fn ($a, $v, $fail) => ($v === null || $v === '' || json_decode((string) $v) !== null || strtolower(trim((string) $v)) === 'null') ? null : $fail('The :attribute must be valid JSON.');
                break;
            default:
                $r[] = 'string';
                if (preg_match('/^(?:var)?char\((\d+)\)/i', $dbType, $m)) {
                    $r[] = 'max:'.$m[1];
                } elseif (str_starts_with(strtolower($dbType), 'text')) {
                    $r[] = 'max:65000';
                }
        }

        return $r;
    }

    private function cast(array $c, mixed $v): mixed
    {
        $nullable = $this->schema['columns'][$c['name']]['nullable'] ?? true;
        if ($c['field_type'] === 'switch') {
            return filter_var($v, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }
        if ($v === null || $v === '') {
            return $nullable ? null : '';
        }

        return $v;
    }

    private function conditionColumns(): array
    {
        $out = [];
        foreach ($this->conditions() as $cond) {
            foreach ($cond['rules'] as $r) {
                $out[] = $r['column'];
            }
        }
        $sc = $this->cfg['status']['column'] ?? null;
        if ($sc) {
            $out[] = $sc;
        }

        return array_values(array_unique($out));
    }

    /** Columns the sync buttons look at (label Push / Retry / Re-sync, Pull needs the Erply id). */
    private function syncColumns(): array
    {
        return array_values(array_filter(['shopify_sync_status', 'shopify_synced_at', 'shopify_sync_error'], fn ($c) => $this->hasColumn($c)));
    }

    /** Builder for the linked table of a column: company-scoped when it has company_id, soft-deleted rows left out. */
    private function refQuery(array $ref): Builder
    {
        $t = $ref['table'];
        $cols = Cache::remember(self::schemaKey($t), self::SCHEMA_TTL, fn () => SchemaInspector::table($t, true))['columns'];
        $q = isset($cols['company_id'])
            ? CompanyDB::table($t)
            : DB::connection(in_array($t, SchemaInspector::allowedTables(), true) ? TenantManager::connectionName() : TenantManager::centralName())->table($t);
        if (isset($cols['deleted_at'])) {
            $q->whereNull($t.'.deleted_at');
        }

        return $q;
    }

    /** The linked-table settings of a column are re-checked on every use: a saved config could be older than the database. */
    private function safeRef(?array $ref): ?array
    {
        if (! $ref) {
            return null;
        }
        $k = json_encode($ref);
        if (! array_key_exists($k, $this->refMemo)) {
            try {
                $this->refMemo[$k] = CrudSchemaMapper::sanitizeRef($ref, $this->table, 'ref');
            } catch (ValidationException) {
                $this->refMemo[$k] = null;
            }
        }

        return $this->refMemo[$k];
    }

    /**
     * Display labels of some ids of a linked table in one query (no N+1).
     *
     * @param  list<mixed>  $ids
     * @return array<string,string> id => label
     */
    private function labelsFor(array $ref, array $ids): array
    {
        $ref = $this->safeRef($ref);
        $ids = array_values(array_unique(array_filter($ids, fn ($v) => is_scalar($v) && $v !== '')));
        if (! $ref || ! $ids) {
            return [];
        }
        $t = $ref['table'];
        $out = [];
        foreach ($this->refQuery($ref)->whereIn($t.'.'.$ref['key'], $ids)->get([$t.'.'.$ref['key'].' as k', $t.'.'.$ref['label_col'].' as l']) as $r) {
            $out[(string) $r->k] = mb_substr((string) $r->l, 0, 200);
        }

        return $out;
    }

    /** Add `<column>__label` to the rows of every linked column in the list. */
    private function withLabels(array $rows, array $list): array
    {
        foreach ($list as $c) {
            if (empty($c['ref'])) {
                continue;
            }
            $labels = $this->labelsFor($c['ref'], array_map(fn ($r) => $r['data'][$c['name']] ?? null, $rows));
            foreach ($rows as &$r) {
                $v = $r['data'][$c['name']] ?? null;
                if ($v !== null && isset($labels[(string) $v])) {
                    $r['data'][$c['name'].'__label'] = $labels[(string) $v];
                }
            }
            unset($r);
        }

        return $rows;
    }

    /**
     * Options for a linked column's select: up to 50 matches of ?q= on the display column (the current value first).
     *
     * @return list<array{value:string,label:string}>
     */
    public function lookup(string $column, string $q = '', mixed $current = null): array
    {
        $c = $this->cols()[$column] ?? null;
        $ref = $c ? $this->safeRef($c['ref'] ?? null) : null;
        abort_unless($ref, 404, 'This column is not linked to another table.');
        $t = $ref['table'];
        $query = $this->refQuery($ref);
        if ($t === 'users' && ! auth()->user()?->isSuperAdmin()) {
            // Only people of the current company may be picked.
            $company = app(\Modules\Company\Services\CurrentCompany::class)->current();
            $query->whereIn('users.id', DB::table('company_user')->where('company_id', $company?->id ?? 0)->select('user_id'));
        }
        $q = trim($q);
        if ($q !== '') {
            $query->where($t.'.'.$ref['label_col'], 'like', '%'.addcslashes($q, '%_\\').'%');
        }
        $out = [];
        foreach ($query->orderBy($t.'.'.$ref['label_col'])->limit(50)->get([$t.'.'.$ref['key'].' as k', $t.'.'.$ref['label_col'].' as l']) as $r) {
            $out[(string) $r->k] = ['value' => (string) $r->k, 'label' => mb_substr((string) $r->l, 0, 200)];
        }
        if ($current !== null && $current !== '' && is_scalar($current) && ! isset($out[(string) $current])) {
            $one = $this->labelsFor($ref, [$current]);
            if ($one) {
                $out = [(string) $current => ['value' => (string) $current, 'label' => $one[(string) $current]]] + $out;
            }
        }

        return array_values($out);
    }

    /** Cut long text for the list (the full value stays in the edit form). */
    private function trim(array $row, array $list): array
    {
        $out = [];
        foreach (array_merge($list, array_map(fn ($c) => ['name' => $c], $this->syncColumns()), array_map(fn ($c) => ['name' => $c], $this->conditionColumns())) as $c) {
            $v = $row[$c['name']] ?? null;
            $out[$c['name']] = is_string($v) && mb_strlen($v) > 200 ? mb_substr($v, 0, 200).'…' : $v;
        }

        return $out;
    }
}
