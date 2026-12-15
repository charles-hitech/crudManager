<?php

namespace Modules\Settings\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Reads what a table looks like now (for SchemaChangeGenerator) and writes the generated migration file.
 * Read-only against the database: information_schema of the current connection only.
 */
class SchemaInspector
{
    /** Tables the UI may change: the tenant tables plus config('ui_columns.extra_tables'). */
    public static function allowedTables(): array
    {
        return array_values(array_unique(array_merge(
            (array) config('tenancy.tables', []),
            (array) config('ui_columns.extra_tables', []),
            self::uiCreatedTables(),
        )));
    }

    /**
     * Tables made with "Create new table": read from the migration file names (`*_ui_create_table_<name>.php`),
     * which are in git, so every environment agrees without a setting in the database.
     *
     * @return list<string>
     */
    public static function uiCreatedTables(?string $dir = null): array
    {
        $out = [];
        foreach (glob(($dir ?? database_path('migrations')).DIRECTORY_SEPARATOR.'*_ui_create_table_*.php') ?: [] as $f) {
            if (preg_match('/_ui_create_table_([a-z][a-z0-9_]*)\.php$/', basename($f), $m)) {
                $out[] = $m[1];
            }
        }

        return array_values(array_unique($out));
    }

    public static function tableExists(string $table): bool
    {
        return DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $table)->exists();
    }

    /** @return list<string> allowed tables that exist in this database */
    public static function existingTables(): array
    {
        $db = DB::connection()->getDatabaseName();
        $have = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', $db)->pluck('TABLE_NAME')->map(fn ($t) => strtolower((string) $t))->all();
        $out = array_values(array_intersect(self::allowedTables(), $have));
        sort($out);

        return $out;
    }

    /** @return array<string,int> approximate row count per allowed table (shown next to the name in the picker) */
    public static function tableRows(bool $all = false): array
    {
        $db = DB::connection()->getDatabaseName();
        $q = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', $db);
        $rows = ($all ? $q : $q->whereIn('TABLE_NAME', self::allowedTables()))->pluck('TABLE_ROWS', 'TABLE_NAME');

        return $rows->mapWithKeys(fn ($n, $t) => [strtolower((string) $t) => (int) $n])->all();
    }

    /** Time limit (milliseconds) of the duplicate check: a big table must not keep the preview busy. */
    public const DUPLICATE_CHECK_MS = 10000;

    /**
     * How many value groups repeat in these columns (counted up to 1000): what a UNIQUE index would trip over.
     * Read-only. Null when the check ran out of time or failed (the caller then only warns).
     * Table and columns are backtick-quoted here and must already be validated names.
     */
    public static function duplicateGroups(string $table, array $columns): ?int
    {
        $cols = array_map(fn ($c) => '`'.str_replace('`', '', (string) $c).'`', $columns);
        $t = '`'.str_replace('`', '', $table).'`';
        $list = implode(', ', $cols);
        $notNull = implode(' AND ', array_map(fn ($c) => "$c IS NOT NULL", $cols)); // NULLs never collide in a unique index

        try {
            $row = DB::selectOne('SELECT /*+ MAX_EXECUTION_TIME('.(int) self::DUPLICATE_CHECK_MS.') */ COUNT(*) AS n FROM '
                ."(SELECT 1 FROM $t WHERE $notNull GROUP BY $list HAVING COUNT(*) > 1 LIMIT 1000) d");

            return (int) $row->n;
        } catch (\Throwable) {
            return null;
        }
    }

    /** `SHOW CREATE TABLE` text (what the table looks like now), for the audit trail. Null when it cannot be read. */
    public static function createStatement(string $table): ?string
    {
        try {
            $row = (array) DB::selectOne('SHOW CREATE TABLE `'.str_replace('`', '', $table).'`');

            return isset($row['Create Table']) ? (string) $row['Create Table'] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Every real table of this database (no views), lower-cased and sorted: what Data Studio may list read-only. @return list<string> */
    public static function baseTables(): array
    {
        $out = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('TABLE_TYPE', 'BASE TABLE')
            ->pluck('TABLE_NAME')->map(fn ($t) => strtolower((string) $t))->unique()->sort()->values()->all();

        return $out;
    }

    /** Column names of every table in one query (for the SQL editor's suggestions). @return array<string, list<string>> */
    public static function columnNames(): array
    {
        $out = [];
        $rows = DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->orderBy('TABLE_NAME')->orderBy('ORDINAL_POSITION')->get(['TABLE_NAME', 'COLUMN_NAME']);
        foreach ($rows as $r) {
            $out[strtolower((string) $r->TABLE_NAME)][] = (string) $r->COLUMN_NAME;
        }

        return $out;
    }

    /**
     * @param  bool  $anyTable  true = describe any table of the database (read-only use by Data Studio); the schema-change
     *                          tools keep the default and stay limited to the whitelist
     *
     * @throws SchemaChangeException when the table is not on the whitelist (or, with $anyTable, does not exist)
     */
    public static function table(string $table, bool $anyTable = false): array
    {
        if (! $anyTable && ! in_array($table, self::allowedTables(), true)) {
            throw new SchemaChangeException('table', "Table \"$table\" is not allowed for UI changes.");
        }
        $db = DB::connection()->getDatabaseName();

        $cols = DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $db)->where('TABLE_NAME', $table)
            ->orderBy('ORDINAL_POSITION')->get(['COLUMN_NAME', 'COLUMN_TYPE', 'IS_NULLABLE', 'COLUMN_DEFAULT', 'EXTRA', 'COLUMN_COMMENT']);
        if ($cols->isEmpty()) {
            throw new SchemaChangeException('table', "Table \"$table\" does not exist.");
        }
        $columns = [];
        foreach ($cols as $c) {
            $columns[(string) $c->COLUMN_NAME] = [
                'type' => (string) $c->COLUMN_TYPE,
                'nullable' => $c->IS_NULLABLE === 'YES',
                'default' => $c->COLUMN_DEFAULT,
                'extra' => (string) $c->EXTRA,
                'comment' => (string) $c->COLUMN_COMMENT,
            ];
        }

        $indexes = [];
        $stats = DB::table('information_schema.STATISTICS')->where('TABLE_SCHEMA', $db)->where('TABLE_NAME', $table)
            ->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')->get(['INDEX_NAME', 'NON_UNIQUE', 'COLUMN_NAME']);
        foreach ($stats as $s) {
            $n = (string) $s->INDEX_NAME;
            $indexes[$n]['columns'][] = (string) $s->COLUMN_NAME;
            $indexes[$n]['unique'] = ! (bool) $s->NON_UNIQUE;
            $indexes[$n]['primary'] = $n === 'PRIMARY';
        }

        $fk = DB::table('information_schema.KEY_COLUMN_USAGE')->where('TABLE_SCHEMA', $db)->whereNotNull('REFERENCED_TABLE_NAME')
            ->where(fn ($q) => $q->where('TABLE_NAME', $table)->orWhere('REFERENCED_TABLE_NAME', $table))
            ->get(['TABLE_NAME', 'COLUMN_NAME', 'REFERENCED_TABLE_NAME', 'REFERENCED_COLUMN_NAME']);
        $fkCols = [];
        $fks = []; // outgoing only: column => the table / column it points at (what Data Studio shows instead of the raw id)
        foreach ($fk as $r) {
            $fkCols[] = $r->TABLE_NAME === $table ? (string) $r->COLUMN_NAME : (string) $r->REFERENCED_COLUMN_NAME;
            if ($r->TABLE_NAME === $table) {
                $fks[(string) $r->COLUMN_NAME] = ['table' => strtolower((string) $r->REFERENCED_TABLE_NAME), 'key' => (string) $r->REFERENCED_COLUMN_NAME];
            }
        }

        $rows = (int) DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', $db)->where('TABLE_NAME', $table)->value('TABLE_ROWS');

        return ['columns' => $columns, 'indexes' => $indexes, 'fk_columns' => array_values(array_unique($fkCols)), 'fks' => $fks, 'rows' => $rows];
    }

    /** @return list<string> absolute directories the file goes into: central, plus tenant for a tenant table */
    private static function targetDirs(array $built): array
    {
        $dirs = [database_path('migrations')];
        if (in_array($built['table'], (array) config('tenancy.tables', []), true)) {
            $dirs[] = database_path('migrations/tenant');
        }

        return $dirs;
    }

    /** File name of the migration: `2026_12_09_140000_<slug>.php`. */
    public static function fileName(array $built, ?int $ts = null): string
    {
        return date('Y_m_d_His', $ts ?? time()).'_'.substr($built['slug'], 0, 120).'.php';
    }

    /**
     * Repository-relative paths the file belongs at (for "Open in GitHub"): nothing is written.
     *
     * @return list<string>
     */
    public static function exportPaths(array $built, ?int $ts = null): array
    {
        $name = self::fileName($built, $ts);
        $paths = ['database/migrations/'.$name];
        if (in_array($built['table'], (array) config('tenancy.tables', []), true)) {
            $paths[] = 'database/migrations/tenant/'.$name;
        }

        return $paths;
    }

    /**
     * Write the migration file. A tenant table also gets the same file in database/migrations/tenant (run per company
     * by `tenant:migrate`), as the earlier shared migrations do.
     *
     * @return list<string> relative paths of the files written
     */
    public static function write(array $built): array
    {
        $dirs = self::targetDirs($built);

        // One timestamp for every copy; bump the second until the name is free in all directories.
        $ts = time();
        do {
            $name = self::fileName($built, $ts++);
            $taken = collect($dirs)->contains(fn ($d) => File::exists($d.DIRECTORY_SEPARATOR.$name));
        } while ($taken);

        $written = [];
        foreach ($dirs as $d) {
            File::ensureDirectoryExists($d);
            File::put($d.DIRECTORY_SEPARATOR.$name, $built['php']);
            $written[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $d.DIRECTORY_SEPARATOR.$name);
        }

        return array_map(fn ($p) => str_replace('\\', '/', $p), $written);
    }
}
