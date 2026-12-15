<?php

namespace Modules\Settings\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * "Search" tab of Migrations & schema (phpMyAdmin "Table search"): one filter per column (column, operator, value) and a
 * paginated, read-only result. Everything is allow-listed and bound: table and column names must exist, operators come from
 * OPERATORS, values are bound parameters. Secret columns (passwords, tokens, keys) can neither be searched nor shown.
 */
class TableSearcher
{
    public const MAX_MS = 5000;

    public const MAX_FILTERS = 25;

    public const MAX_LIST = 200;

    /** operator => takes values (0 = none, 1 = one, 2 = two, 'list' = comma separated) */
    public const OPERATORS = [
        '=' => 1, '!=' => 1, '<' => 1, '<=' => 1, '>' => 1, '>=' => 1,
        'LIKE' => 1, 'LIKE %...%' => 1, 'NOT LIKE' => 1, 'NOT LIKE %...%' => 1,
        'IN' => 'list', 'NOT IN' => 'list', 'BETWEEN' => 2, 'NOT BETWEEN' => 2,
        'IS NULL' => 0, 'IS NOT NULL' => 0,
    ];

    /**
     * @return list<array{name:string,type:string,kind:string,options:list<array{value:string,label:string}>,searchable:bool,nullable:bool}>
     *
     * @throws SchemaChangeException
     */
    public static function columns(string $table): array
    {
        self::assertSearchable($table);
        $out = [];
        foreach (SchemaInspector::table($table, true)['columns'] as $name => $c) {
            $kind = self::kind($c['type']);
            $secret = CrudSchemaMapper::isSecretColumn($name);
            $out[] = [
                'name' => (string) $name, 'type' => $c['type'], 'kind' => $secret ? 'secret' : $kind,
                'options' => $kind === 'enum' ? CrudSchemaMapper::enumValues($c['type']) : [],
                'searchable' => ! $secret && $kind !== 'json' && $kind !== 'blob', 'nullable' => $c['nullable'],
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{column?:mixed,op?:mixed,value?:mixed,value2?:mixed}>  $filters
     * @return array{columns:list<string>,rows:list<array<string,mixed>>,total:int,page:int,pages:int,per_page:int,sql:string,ms:int,used:list<array{column:string,op:string}>}
     *
     * @throws SchemaChangeException
     */
    public static function run(string $table, array $filters, int $page = 1, int $perPage = SqlQueryRunner::DEFAULT_PAGE_SIZE, ?string $sort = null, string $dir = 'asc'): array
    {
        $cols = collect(self::columns($table))->keyBy('name');
        if (count($filters) > self::MAX_FILTERS) {
            throw new SchemaChangeException('filters', 'Too many filters (max '.self::MAX_FILTERS.').');
        }
        $perPage = SqlQueryRunner::pageSize($perPage);
        $page = max(1, $page);
        $dir = strtolower($dir) === 'desc' ? 'desc' : 'asc';

        $q = DB::table($table);
        $used = [];
        foreach ($filters as $f) {
            $name = (string) ($f['column'] ?? '');
            $op = (string) ($f['op'] ?? '');
            $col = $cols->get($name);
            if (! $col) {
                throw new SchemaChangeException('filters', "Unknown column \"$name\".");
            }
            if (! $col['searchable']) {
                throw new SchemaChangeException('filters', "Column \"$name\" cannot be searched.");
            }
            if (! array_key_exists($op, self::OPERATORS)) {
                throw new SchemaChangeException('filters', "Operator \"$op\" is not allowed.");
            }
            if (! self::apply($q, $name, $op, $f['value'] ?? null, $f['value2'] ?? null)) {
                continue; // empty value: column ignored, like phpMyAdmin
            }
            $used[] = ['column' => $name, 'op' => $op];
        }

        $visible = $cols->filter(fn ($c) => $c['kind'] !== 'secret')->keys()->all();
        if (! $visible) {
            throw new SchemaChangeException('table', 'This table has no columns that can be shown.');
        }
        $sortCol = $sort !== null && $sort !== '' && in_array($sort, $visible, true) ? $sort : self::defaultSort($table, $visible);

        $db = DB::connection();
        $g = $db->getQueryGrammar();
        $hint = '/*+ MAX_EXECUTION_TIME('.self::MAX_MS.') */ ';
        $started = microtime(true);
        $readOnly = $db->transactionLevel() === 0;
        $pdo = $db->getPdo();
        try {
            if ($readOnly) {
                $pdo->exec('START TRANSACTION READ ONLY');
            }
            $total = (int) ($q->clone()->selectRaw($hint.'count(*) as c')->first()->c ?? 0);
            $pages = max(1, (int) ceil($total / $perPage));
            $page = min($page, $pages);
            $rowsQ = $q->clone()->selectRaw($hint.implode(', ', array_map(fn ($c) => $g->wrap($c), $visible)))
                ->orderBy($sortCol, $dir)->offset(($page - 1) * $perPage)->limit($perPage);
            $shown = $q->clone()->select('*')->orderBy($sortCol, $dir)->offset(($page - 1) * $perPage)->limit($perPage);
            $sql = self::preview($pdo, $shown->toSql(), $shown->getBindings());
            $all = $q->clone()->select('*')->orderBy($sortCol, $dir);
            $exportSql = self::preview($pdo, $all->toSql(), $all->getBindings());
            $raw = $rowsQ->get();
        } catch (\PDOException|QueryException $e) {
            throw new SchemaChangeException('filters', self::cleanError($e));
        } finally {
            if ($readOnly) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (\Throwable) {
                }
            }
        }

        $rows = [];
        foreach ($raw as $r) {
            $row = [];
            foreach ($visible as $c) {
                $row[$c] = SqlQueryRunner::show($r->{$c});
            }
            $rows[] = $row;
        }

        [$delTable, $pk, $why] = SqlQueryRunner::deletableTable($table);
        $deletable = $delTable !== null && $pk !== null && in_array($pk, $visible, true);

        return ['columns' => $visible, 'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage,
            'sql' => $sql, 'export_sql' => $exportSql, 'table' => $deletable ? $delTable : null, 'pk' => $deletable ? $pk : null, 'deletable' => $deletable, 'why' => $deletable ? null : ($why ?? 'The primary key is not part of the result.'), 'ms' => (int) round((microtime(true) - $started) * 1000), 'used' => $used];
    }

    /** Adds one condition; false when the value is empty (the filter is skipped). */
    private static function apply($q, string $col, string $op, mixed $v, mixed $v2): bool
    {
        $arity = self::OPERATORS[$op];
        $v = is_scalar($v) ? trim((string) $v) : '';
        $v2 = is_scalar($v2) ? trim((string) $v2) : '';
        if ($arity === 0) {
            $op === 'IS NULL' ? $q->whereNull($col) : $q->whereNotNull($col);

            return true;
        }
        if ($v === '') {
            return false;
        }
        if ($arity === 'list') {
            $list = array_values(array_filter(array_map('trim', explode(',', $v)), fn ($x) => $x !== ''));
            if (! $list) {
                return false;
            }
            if (count($list) > self::MAX_LIST) {
                throw new SchemaChangeException('filters', 'Too many values in the list (max '.self::MAX_LIST.').');
            }
            $op === 'IN' ? $q->whereIn($col, $list) : $q->whereNotIn($col, $list);

            return true;
        }
        if ($arity === 2) {
            if ($v2 === '') {
                throw new SchemaChangeException('filters', "Column \"$col\": BETWEEN needs two values.");
            }
            $op === 'BETWEEN' ? $q->whereBetween($col, [$v, $v2]) : $q->whereNotBetween($col, [$v, $v2]);

            return true;
        }
        match ($op) {
            'LIKE %...%' => $q->where($col, 'like', '%'.self::escapeLike($v).'%'),
            'NOT LIKE %...%' => $q->where($col, 'not like', '%'.self::escapeLike($v).'%'),
            'LIKE' => $q->where($col, 'like', $v),
            'NOT LIKE' => $q->where($col, 'not like', $v),
            default => $q->where($col, $op, $v),
        };

        return true;
    }

    public static function escapeLike(string $v): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v);
    }

    private static function kind(string $dbType): string
    {
        $t = strtolower($dbType);

        return match (true) {
            $t === 'tinyint(1)' => 'bool',
            str_starts_with($t, 'enum(') => 'enum',
            (bool) preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|float|double)/', $t) => 'number',
            str_starts_with($t, 'datetime') || str_starts_with($t, 'timestamp') => 'datetime',
            str_starts_with($t, 'date') => 'date',
            str_starts_with($t, 'json') => 'json',
            (bool) preg_match('/(blob|binary)/', $t) => 'blob',
            default => 'text',
        };
    }

    /** @throws SchemaChangeException */
    private static function assertSearchable(string $table): void
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $table) || ! in_array(strtolower($table), SchemaInspector::baseTables(), true)) {
            throw new SchemaChangeException('table', "Table \"$table\" does not exist.");
        }
        if (SqlQueryGuard::isProtected(strtolower($table))) {
            throw new SchemaChangeException('table', "Table \"$table\" is protected and cannot be searched here.");
        }
    }

    private static function defaultSort(string $table, array $visible): string
    {
        $schema = SchemaInspector::table($table, true);
        $pk = $schema['indexes']['PRIMARY']['columns'][0] ?? null;

        return $pk && in_array($pk, $visible, true) ? $pk : $visible[0];
    }

    /** Display only: the query with its values filled in. */
    private static function preview(\PDO $pdo, string $sql, array $bindings): string
    {
        foreach ($bindings as $b) {
            $sql = preg_replace('/\?/', str_replace('\\', '\\\\', TableExporter::sqlValue($pdo, $b)), $sql, 1);
        }

        return $sql;
    }

    private static function cleanError(\Throwable $e): string
    {
        $msg = $e instanceof QueryException && isset($e->errorInfo[2]) ? (string) $e->errorInfo[2] : $e->getMessage();
        if (str_contains($msg, 'maximum statement execution time')) {
            return 'The search took too long. Add a more specific filter.';
        }

        return mb_substr(preg_replace('/\s+/', ' ', $msg), 0, 300);
    }
}
