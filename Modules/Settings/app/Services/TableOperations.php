<?php

namespace Modules\Settings\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * phpMyAdmin-style "Operations" on one table: rename / move, table options, copy, empty (TRUNCATE / DELETE FROM) and drop.
 * Every table name is checked (regex, exists, protected) before it is put into SQL. Protected tables (logins, settings, secrets)
 * are never renamed, altered, emptied, dropped or overwritten; they can only be copied as structure.
 * RENAME / TRUNCATE / DROP commit by themselves in MySQL, so there is no transaction to roll back.
 */
final class TableOperations
{
    public const ROW_FORMATS = ['DEFAULT', 'DYNAMIC', 'FIXED', 'COMPRESSED', 'REDUNDANT', 'COMPACT'];

    public const COPY_MODES = ['structure', 'structure_data', 'data'];

    private static function q(string $name): string
    {
        return '`'.str_replace('`', '', $name).'`';
    }

    private static function name(string $field, string $name): string
    {
        $name = strtolower(trim($name));
        if (! preg_match('/^[a-z0-9_]{1,64}$/', $name)) {
            throw new SchemaChangeException($field, 'Use only letters, numbers and underscores (max 64 characters).');
        }

        return $name;
    }

    /** An existing base table that may be changed (not protected). */
    private static function mutable(string $field, string $table, string $what): string
    {
        $table = self::name($field, $table);
        if (! in_array($table, SchemaInspector::baseTables(), true)) {
            throw new SchemaChangeException($field, "Table \"$table\" does not exist.");
        }
        if (SqlQueryGuard::isProtected($table)) {
            throw new SchemaChangeException($field, "\"$table\" is a protected table (logins, settings, secrets or access rules); it cannot be $what.");
        }

        return $table;
    }

    private static function run(string $sql, string $what): void
    {
        try {
            DB::statement($sql);
        } catch (QueryException $e) {
            $info = $e->errorInfo ?? [];
            $code = (string) ($info[1] ?? '');
            if (in_array($code, ['1451', '1701', '3730'], true) || ($info[0] ?? '') === '23000') {
                throw new SchemaChangeException('table', "$what failed: the table is still referenced by a foreign key of another table.");
            }
            throw new SchemaChangeException('table', "$what failed: ".mb_substr((string) ($info[2] ?? $e->getMessage()), 0, 300));
        }
    }

    /** Current options of a table plus the values the forms may choose from. */
    public static function info(string $table): array
    {
        $table = self::name('table', $table);
        if (! in_array($table, SchemaInspector::baseTables(), true)) {
            throw new SchemaChangeException('table', "Table \"$table\" does not exist.");
        }
        $db = DB::connection()->getDatabaseName();
        $r = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', $db)->where('TABLE_NAME', $table)->first();
        $r = $r ? array_change_key_case((array) $r, CASE_LOWER) : [];

        return [
            'table' => $table,
            'database' => $db,
            'protected' => SqlQueryGuard::isProtected($table),
            'engine' => $r['engine'] ?? null,
            'collation' => $r['table_collation'] ?? null,
            'auto_increment' => isset($r['auto_increment']) ? (int) $r['auto_increment'] : null,
            'row_format' => isset($r['row_format']) ? strtoupper((string) $r['row_format']) : null,
            'comment' => (string) ($r['table_comment'] ?? ''),
            'rows' => (int) ($r['table_rows'] ?? 0),
            'engines' => self::engines(),
            'collations' => self::collations(),
            'row_formats' => self::ROW_FORMATS,
        ];
    }

    /** @return list<string> */
    public static function engines(): array
    {
        try {
            return collect(DB::select('SHOW ENGINES'))->map(fn ($e) => array_change_key_case((array) $e, CASE_LOWER))
                ->filter(fn ($e) => in_array(strtoupper((string) $e['support']), ['YES', 'DEFAULT'], true))
                ->map(fn ($e) => (string) $e['engine'])->sort()->values()->all();
        } catch (\Throwable) {
            return ['InnoDB', 'MyISAM'];
        }
    }

    /** @return list<string> */
    public static function collations(): array
    {
        try {
            return DB::table('information_schema.COLLATIONS')->orderBy('COLLATION_NAME')->pluck('COLLATION_NAME')->map(fn ($c) => (string) $c)->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** RENAME TABLE (also "move": the database stays the same). @return array{sql:string} */
    public static function rename(string $from, string $to): array
    {
        $from = self::mutable('table', $from, 'renamed');
        $to = self::name('new_name', $to);
        if ($to === $from) {
            throw new SchemaChangeException('new_name', 'The new name is the same as the current name.');
        }
        if (SchemaInspector::tableExists($to)) {
            throw new SchemaChangeException('new_name', "A table named \"$to\" already exists.");
        }
        if (SqlQueryGuard::isProtected($to)) {
            throw new SchemaChangeException('new_name', "\"$to\" is a protected table name.");
        }
        $sql = 'RENAME TABLE '.self::q($from).' TO '.self::q($to);
        self::run($sql, 'Rename');

        return ['sql' => $sql];
    }

    /**
     * ALTER TABLE with the given options (only the keys present are changed).
     *
     * @param  array{comment?:?string, engine?:?string, collation?:?string, convert_columns?:bool, auto_increment?:?int, row_format?:?string}  $o
     * @return array{sql:string}
     */
    public static function options(string $table, array $o): array
    {
        $table = self::mutable('table', $table, 'altered');
        $parts = [];

        if (isset($o['engine']) && $o['engine'] !== '') {
            $match = collect(self::engines())->first(fn ($e) => strcasecmp($e, (string) $o['engine']) === 0);
            if (! $match) {
                throw new SchemaChangeException('engine', 'Unknown or unavailable storage engine.');
            }
            $parts[] = 'ENGINE='.$match;
        }
        if (isset($o['collation']) && $o['collation'] !== '') {
            $coll = collect(self::collations())->first(fn ($c) => strcasecmp($c, (string) $o['collation']) === 0);
            if (! $coll) {
                throw new SchemaChangeException('collation', 'Unknown collation.');
            }
            $charset = explode('_', $coll, 2)[0];
            $parts[] = ! empty($o['convert_columns']) ? "CONVERT TO CHARACTER SET $charset COLLATE $coll" : "DEFAULT CHARACTER SET $charset COLLATE $coll";
        }
        if (isset($o['row_format']) && $o['row_format'] !== '') {
            $rf = strtoupper((string) $o['row_format']);
            if (! in_array($rf, self::ROW_FORMATS, true)) {
                throw new SchemaChangeException('row_format', 'Unknown ROW_FORMAT.');
            }
            $parts[] = 'ROW_FORMAT='.$rf;
        }
        if (isset($o['auto_increment']) && $o['auto_increment'] !== '' && $o['auto_increment'] !== null) {
            $ai = (int) $o['auto_increment'];
            if ($ai < 1) {
                throw new SchemaChangeException('auto_increment', 'AUTO_INCREMENT must be 1 or more.');
            }
            $parts[] = 'AUTO_INCREMENT='.$ai;
        }
        if (array_key_exists('comment', $o) && $o['comment'] !== null) {
            $c = (string) $o['comment'];
            if (mb_strlen($c) > 2048) {
                throw new SchemaChangeException('comment', 'The comment is too long (max 2048 characters).');
            }
            $parts[] = 'COMMENT='.DB::getPdo()->quote($c);
        }
        if (! $parts) {
            throw new SchemaChangeException('table', 'Nothing to change.');
        }
        $sql = 'ALTER TABLE '.self::q($table).' '.implode(', ', $parts);
        self::run($sql, 'Changing the table options');

        return ['sql' => $sql];
    }

    /** @return list<string> column names, in order */
    private static function columns(string $table): array
    {
        return DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('TABLE_NAME', $table)
            ->orderBy('ORDINAL_POSITION')->pluck('COLUMN_NAME')->map(fn ($c) => (string) $c)->all();
    }

    /**
     * Copy a table. Modes: structure | structure_data | data (into an existing table with the same columns).
     *
     * @return array{sql:string, target:string, rows:int}
     */
    public static function copy(string $from, string $to, string $mode, bool $dropTarget = false, bool $autoIncrement = false, bool $constraints = true): array
    {
        $from = self::name('table', $from);
        if (! in_array($from, SchemaInspector::baseTables(), true)) {
            throw new SchemaChangeException('table', "Table \"$from\" does not exist.");
        }
        $to = self::name('new_name', $to);
        if (! in_array($mode, self::COPY_MODES, true)) {
            throw new SchemaChangeException('mode', 'Choose what to copy.');
        }
        if ($to === $from) {
            throw new SchemaChangeException('new_name', 'The target must be a different table.');
        }
        if (SqlQueryGuard::isProtected($to)) {
            throw new SchemaChangeException('new_name', "\"$to\" is a protected table name.");
        }
        if ($mode !== 'structure' && SqlQueryGuard::isProtected($from)) {
            throw new SchemaChangeException('mode', "The data of \"$from\" is protected; only its structure can be copied.");
        }

        $exists = SchemaInspector::tableExists($to);
        $sqls = [];
        $withStructure = $mode !== 'data';

        if ($withStructure) {
            if ($exists) {
                if (! $dropTarget) {
                    throw new SchemaChangeException('new_name', "A table named \"$to\" already exists. Tick \"Add DROP TABLE\" to replace it.");
                }
                $sqls[] = 'DROP TABLE '.self::q($to);
            }
            $sqls[] = 'CREATE TABLE '.self::q($to).' LIKE '.self::q($from);
        } else {
            if (! $exists) {
                throw new SchemaChangeException('new_name', "Table \"$to\" does not exist. \"Data only\" copies into an existing table.");
            }
            if (self::columns($from) !== self::columns($to)) {
                throw new SchemaChangeException('new_name', 'The two tables do not have the same columns.');
            }
        }

        $fkAlters = [];
        if ($withStructure && $constraints) {
            $create = (string) SchemaInspector::createStatement($from);
            if (preg_match_all('/^\s*CONSTRAINT\s+`[^`]+`\s+(FOREIGN KEY .+?)(?:,)?\s*$/mi', $create, $m)) {
                foreach ($m[1] as $i => $def) {
                    $fkAlters[] = 'ALTER TABLE '.self::q($to).' ADD CONSTRAINT `'.substr($to, 0, 50).'_fk'.($i + 1).'` '.$def;
                }
            }
        }

        $rows = 0;
        try {
            foreach ($sqls as $s) {
                self::run($s, 'Copy');
            }
            if ($withStructure && ! $autoIncrement) {
                self::run('ALTER TABLE '.self::q($to).' AUTO_INCREMENT=1', 'Copy');
            }
            if ($mode !== 'structure') {
                $cols = implode(', ', array_map([self::class, 'q'], self::columns($from)));
                $rows = (int) DB::affectingStatement('INSERT INTO '.self::q($to)." ($cols) SELECT $cols FROM ".self::q($from));
                if ($autoIncrement && $withStructure) {
                    $next = (int) (DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('TABLE_NAME', $from)->value('AUTO_INCREMENT') ?? 0);
                    if ($next > 1) {
                        self::run('ALTER TABLE '.self::q($to).' AUTO_INCREMENT='.$next, 'Copy');
                    }
                }
            } elseif ($autoIncrement) {
                $next = (int) (DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('TABLE_NAME', $from)->value('AUTO_INCREMENT') ?? 0);
                if ($next > 1) {
                    self::run('ALTER TABLE '.self::q($to).' AUTO_INCREMENT='.$next, 'Copy');
                }
            }
            foreach ($fkAlters as $s) {
                self::run($s, 'Adding the foreign keys to the copy');
            }
        } catch (QueryException $e) {
            throw new SchemaChangeException('table', 'Copy failed: '.mb_substr((string) ($e->errorInfo[2] ?? $e->getMessage()), 0, 300));
        }

        return ['sql' => implode('; ', array_merge($sqls, $mode !== 'structure' ? ['INSERT INTO '.self::q($to).' SELECT … FROM '.self::q($from)] : [], $fkAlters)), 'target' => $to, 'rows' => $rows];
    }

    /** @return array{sql:string} */
    public static function truncate(string $table): array
    {
        $table = self::mutable('table', $table, 'emptied');
        $sql = 'TRUNCATE TABLE '.self::q($table);
        self::run($sql, 'Truncate');

        return ['sql' => $sql];
    }

    /** DELETE FROM without WHERE (slower than TRUNCATE, keeps AUTO_INCREMENT, works with foreign keys that allow it). @return array{sql:string, deleted:int} */
    public static function deleteAll(string $table): array
    {
        $table = self::mutable('table', $table, 'emptied');
        $sql = 'DELETE FROM '.self::q($table);
        try {
            $n = DB::affectingStatement($sql);
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? '') === '23000') {
                throw new SchemaChangeException('table', 'Delete failed: rows are still referenced by a foreign key of another table.');
            }
            throw new SchemaChangeException('table', 'Delete failed: '.mb_substr((string) ($e->errorInfo[2] ?? $e->getMessage()), 0, 300));
        }

        return ['sql' => $sql, 'deleted' => $n];
    }

    public const TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double', 'bit', 'boolean',
        'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'binary', 'varbinary',
        'date', 'datetime', 'timestamp', 'time', 'year', 'json', 'enum', 'set'];

    private const NUMERIC = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double'];

    private const TEXTUAL = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'enum', 'set'];

    /** Types that cannot take a plain literal DEFAULT. */
    private const NO_LITERAL_DEFAULT = ['tinytext', 'text', 'mediumtext', 'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'json'];

    /**
     * Columns of a table like phpMyAdmin's Structure tab, with key flags and how each default is set.
     *
     * @return array{table:string, protected:bool, columns:list<array<string,mixed>>, types:list<string>, collations:list<string>}
     */
    public static function structure(string $table): array
    {
        $table = self::name('table', $table);
        if (! in_array($table, SchemaInspector::baseTables(), true)) {
            throw new SchemaChangeException('table', "Table \"$table\" does not exist.");
        }
        $db = DB::connection()->getDatabaseName();

        $keys = [];
        foreach (DB::table('information_schema.STATISTICS')->where('TABLE_SCHEMA', $db)->where('TABLE_NAME', $table)->get(['INDEX_NAME', 'NON_UNIQUE', 'COLUMN_NAME', 'SEQ_IN_INDEX']) as $s) {
            $c = (string) $s->COLUMN_NAME;
            if ($s->INDEX_NAME === 'PRIMARY') {
                $keys[$c]['primary'] = true;
            } elseif (! $s->NON_UNIQUE && (int) $s->SEQ_IN_INDEX === 1) {
                $keys[$c]['unique'] = true;
            } else {
                $keys[$c]['index'] = true;
            }
        }
        $fk = [];
        foreach (DB::table('information_schema.KEY_COLUMN_USAGE')->where('TABLE_SCHEMA', $db)->whereNotNull('REFERENCED_TABLE_NAME')
            ->where(fn ($q) => $q->where('TABLE_NAME', $table)->orWhere('REFERENCED_TABLE_NAME', $table))
            ->get(['TABLE_NAME', 'COLUMN_NAME', 'REFERENCED_TABLE_NAME', 'REFERENCED_COLUMN_NAME']) as $r) {
            $fk[strtolower($r->TABLE_NAME) === $table ? (string) $r->COLUMN_NAME : (string) $r->REFERENCED_COLUMN_NAME] = true;
        }

        $cols = [];
        foreach (DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $db)->where('TABLE_NAME', $table)->orderBy('ORDINAL_POSITION')->get() as $c) {
            $c = array_change_key_case((array) $c, CASE_LOWER);
            $name = (string) $c['column_name'];
            $type = (string) $c['column_type'];
            $extra = strtolower((string) $c['extra']);
            $nullable = $c['is_nullable'] === 'YES';
            $def = $c['column_default'];
            $expr = str_contains($extra, 'default_generated');
            if ($expr && preg_match('/^current_timestamp(\(\d*\))?$/i', (string) $def)) {
                $kind = 'current_timestamp';
            } elseif ($expr) {
                $kind = 'expression';
            } elseif ($def === null) {
                $kind = $nullable ? 'null' : 'none';
            } else {
                $kind = 'value';
            }
            $cols[] = [
                'position' => (int) $c['ordinal_position'],
                'name' => $name,
                'type' => $type,
                'data_type' => strtolower((string) $c['data_type']),
                'unsigned' => (bool) preg_match('/\bunsigned\b/i', $type),
                'collation' => $c['collation_name'],
                'nullable' => $nullable,
                'default' => $kind === 'value' ? (string) $def : ($kind === 'current_timestamp' || $kind === 'expression' ? (string) $def : null),
                'default_kind' => $kind,
                'extra' => (string) $c['extra'],
                'comment' => (string) $c['column_comment'],
                'generated' => str_contains($extra, 'generated') && ! $expr,
                'primary' => ! empty($keys[$name]['primary']),
                'unique' => ! empty($keys[$name]['unique']),
                'index' => ! empty($keys[$name]['index']),
                'fk' => ! empty($fk[$name]),
            ];
        }

        return ['table' => $table, 'protected' => SqlQueryGuard::isProtected($table), 'columns' => $cols, 'types' => self::TYPES, 'collations' => self::collations()];
    }

    /** One column of the table by name (exact, case-insensitive), or an exception. */
    private static function column(string $table, string $name): array
    {
        foreach (self::structure($table)['columns'] as $c) {
            if (strcasecmp($c['name'], $name) === 0) {
                return $c;
            }
        }
        throw new SchemaChangeException('column', "Column \"$name\" does not exist in \"$table\".");
    }

    /**
     * ALTER TABLE ... CHANGE: rename and / or redefine one column.
     *
     * @param  array{name?:string, type?:string, unsigned?:bool, collation?:?string, nullable?:bool, default_kind?:string, default?:?string, comment?:?string}  $d
     * @return array{sql:string, column:string}
     */
    public static function changeColumn(string $table, string $column, array $d): array
    {
        $table = self::mutable('table', $table, 'altered');
        $old = self::column($table, $column);
        if ($old['generated']) {
            throw new SchemaChangeException('column', "\"{$old['name']}\" is a generated column; change it with SQL.");
        }
        if ($old['default_kind'] === 'expression') {
            throw new SchemaChangeException('column', "\"{$old['name']}\" has an expression default; change it with SQL.");
        }

        $new = self::name('name', (string) ($d['name'] ?? $old['name']));
        if (strcasecmp($new, $old['name']) !== 0) {
            foreach (self::structure($table)['columns'] as $c) {
                if (strcasecmp($c['name'], $new) === 0) {
                    throw new SchemaChangeException('name', "A column named \"$new\" already exists.");
                }
            }
        } else {
            $new = $old['name']; // keep the original spelling
        }

        // Type: base name + optional (args) + optional unsigned
        $rawType = strtolower(trim((string) ($d['type'] ?? '')));
        if (! preg_match('/^([a-z]+)\s*(?:\((.+)\))?\s*(unsigned)?\s*$/s', $rawType, $m) || ! in_array($m[1], self::TYPES, true)) {
            throw new SchemaChangeException('type', 'Unknown column type.');
        }
        $base = $m[1];
        $args = $m[2] ?? '';
        if ($args !== '') {
            $ok = in_array($base, ['enum', 'set'], true)
                ? preg_match("/^'(?:[^'\\\\]|''|\\\\.)*'(?:\\s*,\\s*'(?:[^'\\\\]|''|\\\\.)*')*$/", $args)
                : preg_match('/^\d{1,4}(\s*,\s*\d{1,2})?$/', $args);
            if (! $ok) {
                throw new SchemaChangeException('type', 'The length / values of the type are not valid.');
            }
        } elseif (in_array($base, ['enum', 'set', 'varchar', 'varbinary'], true)) {
            throw new SchemaChangeException('type', "\"$base\" needs a length".(in_array($base, ['enum', 'set'], true) ? ' / values.' : '.'));
        }
        $unsigned = (! empty($d['unsigned']) || ! empty($m[3])) && in_array($base, self::NUMERIC, true);
        $def = $base.($args !== '' ? "($args)" : '').($unsigned ? ' UNSIGNED' : '');

        if (in_array($base, self::TEXTUAL, true)) {
            $coll = (string) ($d['collation'] ?? '');
            if ($coll !== '') {
                $match = collect(self::collations())->first(fn ($c) => strcasecmp($c, $coll) === 0);
                if (! $match) {
                    throw new SchemaChangeException('collation', 'Unknown collation.');
                }
                $def .= ' CHARACTER SET '.explode('_', $match, 2)[0].' COLLATE '.$match;
            }
        }

        $nullable = (bool) ($d['nullable'] ?? false);
        $def .= $nullable ? ' NULL' : ' NOT NULL';

        $auto = str_contains(strtolower($old['extra']), 'auto_increment');
        $kind = (string) ($d['default_kind'] ?? 'none');
        if ($auto) {
            if ($nullable || ! in_array($base, self::NUMERIC, true)) {
                throw new SchemaChangeException('type', 'An AUTO_INCREMENT column must stay a NOT NULL number.');
            }
            $def .= ' AUTO_INCREMENT';
        } else {
            switch ($kind) {
                case 'none':
                    break;
                case 'null':
                    if (! $nullable) {
                        throw new SchemaChangeException('default', 'DEFAULT NULL needs the column to allow NULL.');
                    }
                    $def .= ' DEFAULT NULL';
                    break;
                case 'current_timestamp':
                    if (! in_array($base, ['datetime', 'timestamp'], true)) {
                        throw new SchemaChangeException('default', 'CURRENT_TIMESTAMP only works for datetime / timestamp columns.');
                    }
                    $def .= ' DEFAULT CURRENT_TIMESTAMP';
                    break;
                case 'value':
                    if (in_array($base, self::NO_LITERAL_DEFAULT, true)) {
                        throw new SchemaChangeException('default', "A \"$base\" column cannot have a fixed default value.");
                    }
                    $val = (string) ($d['default'] ?? '');
                    if (mb_strlen($val) > 255) {
                        throw new SchemaChangeException('default', 'The default value is too long.');
                    }
                    $def .= ' DEFAULT '.DB::getPdo()->quote($val);
                    break;
                default:
                    throw new SchemaChangeException('default', 'Unknown default option.');
            }
        }
        if (in_array($base, ['datetime', 'timestamp'], true) && stripos($old['extra'], 'on update current_timestamp') !== false) {
            $def .= ' ON UPDATE CURRENT_TIMESTAMP';
        }

        $comment = (string) ($d['comment'] ?? '');
        if (mb_strlen($comment) > 1024) {
            throw new SchemaChangeException('comment', 'The comment is too long (max 1024 characters).');
        }
        if ($comment !== '') {
            $def .= ' COMMENT '.DB::getPdo()->quote($comment);
        }

        $sql = 'ALTER TABLE '.self::q($table).' CHANGE '.self::q($old['name']).' '.self::q($new).' '.$def;
        self::run($sql, 'Changing the column');

        return ['sql' => $sql, 'column' => $new];
    }

    /** @return array{sql:string, column:string} */
    public static function dropColumn(string $table, string $column): array
    {
        $table = self::mutable('table', $table, 'altered');
        $s = self::structure($table);
        $col = self::column($table, $column);
        if (count($s['columns']) <= 1) {
            throw new SchemaChangeException('column', 'A table needs at least one column; drop the table instead.');
        }
        if ($col['primary']) {
            throw new SchemaChangeException('column', "\"{$col['name']}\" is part of the PRIMARY KEY; it cannot be dropped here.");
        }
        if ($col['fk']) {
            throw new SchemaChangeException('column', "\"{$col['name']}\" is used by a foreign key; remove the foreign key first.");
        }
        $sql = 'ALTER TABLE '.self::q($table).' DROP COLUMN '.self::q($col['name']);
        self::run($sql, 'Dropping the column');

        return ['sql' => $sql, 'column' => $col['name']];
    }

    /** @return array{sql:string} */
    public static function drop(string $table): array
    {
        $table = self::mutable('table', $table, 'dropped');
        $sql = 'DROP TABLE '.self::q($table);
        self::run($sql, 'Drop');

        return ['sql' => $sql];
    }
}
