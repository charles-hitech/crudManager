<?php

namespace Modules\Settings\Services;

/**
 * Turns a validated "schema change" request into the source of a migration file. It never runs SQL and never
 * touches the database: the caller passes in what the table looks like now ($schema, see SchemaInspector).
 * Every identifier that ends up in the file is checked here first, so nothing typed in the UI is ever pasted raw.
 *
 * Supported: add_column, add_index, drop_index, widen_type. Drop column / rename / narrowing are not offered.
 *
 * $schema = [
 *   'columns'    => [name => ['type' => 'varchar(100)', 'nullable' => bool, 'default' => ?string, 'extra' => '', 'comment' => '']],
 *   'indexes'    => [name => ['columns' => [..], 'unique' => bool, 'primary' => bool]],
 *   'fk_columns' => [column, ...],   // columns used by a foreign key (either side)
 *   'rows'       => int,             // approximate row count
 * ]
 */
class SchemaChangeGenerator
{
    public const OPERATIONS = ['create_table', 'add_column', 'add_index', 'drop_index', 'widen_type'];

    /**
     * Column types offered in the UI (MySQL names, like phpMyAdmin). Single source of truth: the UI gets this list too.
     * kind: how a default value is checked. param: extra input (length | decimal | values | none).
     * range: [min, max, unsigned max] for the integer family. 'default' false = no default value allowed (column must be nullable).
     */
    public const TYPES = [
        'tinyint' => ['group' => 'Numeric', 'method' => 'tinyInteger', 'kind' => 'int', 'param' => 'none', 'unsigned' => true, 'default' => true, 'index' => true, 'range' => [-128, 127, 255]],
        'smallint' => ['group' => 'Numeric', 'method' => 'smallInteger', 'kind' => 'int', 'param' => 'none', 'unsigned' => true, 'default' => true, 'index' => true, 'range' => [-32768, 32767, 65535]],
        'mediumint' => ['group' => 'Numeric', 'method' => 'mediumInteger', 'kind' => 'int', 'param' => 'none', 'unsigned' => true, 'default' => true, 'index' => true, 'range' => [-8388608, 8388607, 16777215]],
        'int' => ['group' => 'Numeric', 'method' => 'integer', 'kind' => 'int', 'param' => 'none', 'unsigned' => true, 'default' => true, 'index' => true, 'range' => [-2147483648, 2147483647, 4294967295]],
        'bigint' => ['group' => 'Numeric', 'method' => 'bigInteger', 'kind' => 'int', 'param' => 'none', 'unsigned' => true, 'default' => true, 'index' => true, 'range' => [-999999999999999999, 999999999999999999, 999999999999999999]],
        'decimal' => ['group' => 'Numeric', 'method' => 'decimal', 'kind' => 'decimal', 'param' => 'decimal', 'unsigned' => true, 'default' => true, 'index' => true],
        'float' => ['group' => 'Numeric', 'method' => 'float', 'kind' => 'float', 'param' => 'none', 'unsigned' => false, 'default' => true, 'index' => true],
        'double' => ['group' => 'Numeric', 'method' => 'double', 'kind' => 'float', 'param' => 'none', 'unsigned' => false, 'default' => true, 'index' => true],
        'boolean' => ['group' => 'Numeric', 'method' => 'boolean', 'kind' => 'bool', 'param' => 'none', 'unsigned' => false, 'default' => true, 'index' => true],
        'char' => ['group' => 'String', 'method' => 'char', 'kind' => 'char', 'param' => 'length', 'unsigned' => false, 'default' => true, 'index' => true],
        'varchar' => ['group' => 'String', 'method' => 'string', 'kind' => 'char', 'param' => 'length', 'unsigned' => false, 'default' => true, 'index' => true],
        'tinytext' => ['group' => 'String', 'method' => 'tinyText', 'kind' => 'text', 'param' => 'none', 'unsigned' => false, 'default' => false, 'index' => false],
        'text' => ['group' => 'String', 'method' => 'text', 'kind' => 'text', 'param' => 'none', 'unsigned' => false, 'default' => false, 'index' => false],
        'mediumtext' => ['group' => 'String', 'method' => 'mediumText', 'kind' => 'text', 'param' => 'none', 'unsigned' => false, 'default' => false, 'index' => false],
        'longtext' => ['group' => 'String', 'method' => 'longText', 'kind' => 'text', 'param' => 'none', 'unsigned' => false, 'default' => false, 'index' => false],
        'enum' => ['group' => 'String', 'method' => 'enum', 'kind' => 'enum', 'param' => 'values', 'unsigned' => false, 'default' => true, 'index' => true],
        'set' => ['group' => 'String', 'method' => 'set', 'kind' => 'set', 'param' => 'values', 'unsigned' => false, 'default' => false, 'index' => true],
        'date' => ['group' => 'Date and time', 'method' => 'date', 'kind' => 'date', 'param' => 'none', 'unsigned' => false, 'default' => false, 'index' => true],
        'datetime' => ['group' => 'Date and time', 'method' => 'dateTime', 'kind' => 'datetime', 'param' => 'none', 'unsigned' => false, 'default' => true, 'index' => true],
        'timestamp' => ['group' => 'Date and time', 'method' => 'timestamp', 'kind' => 'datetime', 'param' => 'none', 'unsigned' => false, 'default' => true, 'index' => true],
        'time' => ['group' => 'Date and time', 'method' => 'time', 'kind' => 'date', 'param' => 'none', 'unsigned' => false, 'default' => false, 'index' => true],
        'year' => ['group' => 'Date and time', 'method' => 'year', 'kind' => 'date', 'param' => 'none', 'unsigned' => false, 'default' => false, 'index' => true],
        'json' => ['group' => 'JSON', 'method' => 'json', 'kind' => 'json', 'param' => 'none', 'unsigned' => false, 'default' => false, 'index' => false],
    ];

    /** The type list for the UI dropdown. */
    public static function catalog(): array
    {
        $out = [];
        foreach (self::TYPES as $name => $t) {
            $out[] = ['value' => $name, 'label' => strtoupper($name), 'group' => $t['group'], 'param' => $t['param'], 'kind' => $t['kind'],
                'unsigned' => $t['unsigned'], 'default' => $t['default'], 'index' => $t['index']];
        }

        return $out;
    }

    private const RESERVED = [
        'add', 'all', 'alter', 'and', 'as', 'by', 'column', 'create', 'delete', 'desc', 'drop', 'group', 'index', 'insert',
        'key', 'order', 'primary', 'select', 'table', 'update', 'where', 'id', 'created_at', 'updated_at', 'deleted_at',
    ];

    private const INT_ORDER = ['tinyint' => 1, 'smallint' => 2, 'mediumint' => 3, 'int' => 4, 'bigint' => 5];

    /**
     * @param  array<string,mixed>  $in  operation, table, column, type, length, precision, scale, nullable, default, comment, columns, unique, index, to
     * @return array{operation:string,table:string,slug:string,summary:string,php:string,sql:list<string>,warnings:list<string>,destructive:bool}
     *
     * @throws SchemaChangeException
     */
    public static function build(array $in, array $schema, string $by = 'system', ?string $date = null): array
    {
        $op = (string) ($in['operation'] ?? '');
        if (! in_array($op, self::OPERATIONS, true)) {
            throw new SchemaChangeException('operation', 'Choose what to do with the table.');
        }
        $table = (string) ($in['table'] ?? '');
        self::ident($table, 'table', 64);

        $r = match ($op) {
            'create_table' => self::createTable($in, $table, $schema),
            'add_column' => self::addColumn($in, $table, $schema),
            'add_index' => self::addIndex($in, $table, $schema),
            'drop_index' => self::dropIndex($in, $table, $schema),
            'widen_type' => self::widenType($in, $table, $schema),
        };

        $warnings = $r['warnings'] ?? [];
        $big = (int) ($schema['rows'] ?? 0);
        if ($big >= (int) ($in['_big_rows'] ?? 100000)) {
            $warnings[] = 'About '.number_format($big).' rows: this ALTER can lock the table for a while. Run it off-peak.';
        }

        $header = '/** Generated from System Monitor > Database > Schema change by '.preg_replace('/[^A-Za-z0-9 _.@-]/', '', $by).' on '.($date ?? date('Y-m-d H:i')).'. '.$r['summary'].' */';

        if (isset($r['whole'])) { // create_table: its own file layout (no "table must exist" guard)
            $php = str_replace('{HEADER}', $header, $r['whole']);
        } else {
            $php = "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Schema;\n\n"
                .$header."\nreturn new class extends Migration\n{\n"
                ."    public function up(): void\n    {\n        \$schema = Schema::connection(\$this->getConnection());\n"
                .'        if (! $schema->hasTable('.var_export($table, true).")) {\n            return;\n        }\n\n"
                .$r['up']
                ."    }\n\n    public function down(): void\n    {\n        \$schema = Schema::connection(\$this->getConnection());\n"
                .'        if (! $schema->hasTable('.var_export($table, true).")) {\n            return;\n        }\n\n"
                .$r['down']
                ."    }\n};\n";
        }

        return [
            'operation' => $op,
            'table' => $table,
            'slug' => $r['slug'],
            'summary' => $r['summary'],
            'php' => $php,
            'sql' => $r['sql'],
            'warnings' => $warnings,
            'destructive' => $op === 'drop_index',
        ];
    }

    // ------------------------------------------------------------------ operations

    public const MAX_ADD_COLUMNS = 20;

    /**
     * One or several columns in one migration. `$in['columns']` = list of column rows (the UI grid); without it
     * the top-level fields describe a single column (older callers, tests).
     */
    private static function addColumn(array $in, string $table, array $schema): array
    {
        $rows = isset($in['columns']) && is_array($in['columns']) && $in['columns'] !== [] && is_array(reset($in['columns']))
            ? array_values($in['columns']) : null;
        $multi = $rows !== null;
        $rows ??= [$in];
        if (count($rows) > self::MAX_ADD_COLUMNS) {
            throw new SchemaChangeException('columns', 'Add at most '.self::MAX_ADD_COLUMNS.' columns in one go.');
        }

        $t = var_export($table, true);
        $up = '';
        $down = '';
        $sqls = [];
        $warnings = [];
        $names = [];
        $labels = [];
        foreach ($rows as $i => $row) {
            if (! is_array($row)) {
                throw new SchemaChangeException('columns', 'Column '.($i + 1).' is not valid.');
            }
            try {
                $s = self::columnSpec($row, $table, $schema, false);
            } catch (SchemaChangeException $e) {
                throw $multi ? new SchemaChangeException('columns', 'Column '.($i + 1).': '.$e->getMessage()) : $e;
            }
            // Later rows must see this one: duplicate names and index names inside the same request.
            $schema['columns'][$s['col']] = ['type' => $s['sqlType'], 'nullable' => $s['nullable'], 'default' => null, 'extra' => '', 'comment' => ''];
            foreach ($s['indexes'] as [, $ixName]) {
                $schema['indexes'][$ixName] = ['columns' => [$s['col']], 'unique' => false, 'primary' => false];
            }

            $col = $s['col'];
            $c = var_export($col, true);
            $ixCalls = '';
            $dropIx = '';
            foreach ($s['indexes'] as [$kind, $name]) {
                $n = var_export($name, true);
                $ixCalls .= "\n                \$table->$kind([".$c.'], '.$n.');';
                $dropIx .= "        if (\$schema->hasIndex($t, $n)) {\n            \$schema->table($t, function (Blueprint \$table) {\n                \$table->dropIndex($n);\n            });\n        }\n";
            }
            $chain = $s['chain'];
            $up .= "        if (! \$schema->hasColumn($t, $c)) {\n            \$schema->table($t, function (Blueprint \$table) {\n                $chain;$ixCalls\n            });\n        }\n";
            // down() goes in reverse order: last column first.
            $down = $dropIx."        if (\$schema->hasColumn($t, $c)) {\n            \$schema->table($t, function (Blueprint \$table) {\n                \$table->dropColumn($c);\n            });\n        }\n".$down;
            $sqls = array_merge($sqls, ['ALTER TABLE `'.$table.'` ADD '.$s['sqlDef']], $s['indexSql']);
            foreach ($s['warnings'] as $w) {
                $warnings[] = $multi ? "$col: $w" : $w;
            }
            $names[] = $col;
            $labels[] = $col.' ('.$s['sqlType'].($s['unsigned'] ? ' unsigned' : '').($s['nullable'] ? ', nullable' : '').$s['ixLabel'].')';
        }
        if (! $names) {
            throw new SchemaChangeException('columns', 'Add at least one column.');
        }

        return [
            'slug' => count($names) === 1 ? "ui_add_{$names[0]}_to_$table" : 'ui_add_'.$names[0].'_and_'.(count($names) - 1)."_more_to_$table",
            'summary' => count($names) === 1 ? "Add column $table.{$labels[0]}." : "Add columns to $table: ".implode(', ', $labels).'.',
            'up' => $up,
            'down' => $down,
            'sql' => $sqls,
            'warnings' => $warnings,
        ];
    }

    /**
     * One column definition, shared by "add column" and "create table": validates every input and returns the Blueprint
     * chain, the SQL definition and the optional single-column indexes. $newTable = the table is empty, so the
     * "must be nullable or have a default" and the unique-column rules for existing rows do not apply.
     */
    private static function columnSpec(array $in, string $table, array $schema, bool $newTable): array
    {
        $col = (string) ($in['column'] ?? '');
        self::ident($col, 'column', 40);
        if (in_array($col, self::RESERVED, true)) {
            throw new SchemaChangeException('column', "\"$col\" is a reserved name. Pick another one.");
        }
        if (isset($schema['columns'][$col])) {
            throw new SchemaChangeException('column', "Column \"$col\" already exists in $table.");
        }

        $type = (string) ($in['type'] ?? '');
        $def = self::TYPES[$type] ?? null;
        if (! $def) {
            throw new SchemaChangeException('type', 'Choose a column type from the list.');
        }
        $nullable = filter_var($in['nullable'] ?? false, FILTER_VALIDATE_BOOL);
        $default = array_key_exists('default', $in) && $in['default'] !== null ? (string) $in['default'] : '';
        $hasDefault = $default !== '';
        $unsigned = filter_var($in['unsigned'] ?? false, FILTER_VALIDATE_BOOL);
        // Optional indexes created together with the column: INDEX, UNIQUE, or both.
        $wantIndex = filter_var($in['col_index'] ?? false, FILTER_VALIDATE_BOOL);
        $wantUnique = filter_var($in['col_unique'] ?? false, FILTER_VALIDATE_BOOL);

        // Type parameters: Blueprint arguments and the SQL type shown in the preview.
        $args = var_export($col, true);
        $sqlType = $type;
        $len = $p = $s = 0;
        $values = [];
        switch ($def['param']) {
            case 'length':
                $len = self::int($in['length'] ?? 255, 'length', 1, 255);
                $args .= ', '.$len;
                $sqlType = "$type($len)";
                break;
            case 'decimal':
                [$p, $s] = self::decimalSpec($in);
                $args .= ", $p, $s";
                $sqlType = "decimal($p,$s)";
                break;
            case 'values':
                $values = self::enumValues((string) ($in['values'] ?? ''));
                $args .= ', ['.implode(', ', array_map(fn ($v) => var_export($v, true), $values)).']';
                $sqlType = $type.'('.implode(',', array_map(fn ($v) => "'".$v."'", $values)).')';
                break;
        }
        if ($type === 'float') {
            $args .= ', 24'; // Blueprint's default precision 53 would make a DOUBLE
        }
        if ($type === 'boolean') {
            $sqlType = 'tinyint(1)';
        }
        if ($unsigned && ! $def['unsigned']) {
            throw new SchemaChangeException('unsigned', 'UNSIGNED applies to integer and decimal columns only.');
        }

        // Safe on a big table: the new column must accept the rows that already exist.
        if (! $newTable && ! $nullable && ! $hasDefault) {
            throw new SchemaChangeException('nullable', 'Make the column nullable or give it a default value, so existing rows stay valid.');
        }
        if ($hasDefault && ! $def['default']) {
            throw new SchemaChangeException('default', "A $type column cannot have a default here. Make it nullable instead.");
        }

        $chain = "\$table->{$def['method']}($args)";
        $sql = "`$col` $sqlType";
        if ($unsigned) {
            $chain .= '->unsigned()';
            $sql .= ' UNSIGNED';
        }
        if ($nullable) {
            $chain .= '->nullable()';
            $sql .= ' NULL';
        } else {
            $sql .= ' NOT NULL';
        }
        if ($hasDefault) {
            if ($def['kind'] === 'datetime') {
                if (strtoupper($default) !== 'CURRENT_TIMESTAMP') {
                    throw new SchemaChangeException('default', 'Use CURRENT_TIMESTAMP, or leave the default empty.');
                }
                $chain .= '->useCurrent()';
                $sql .= ' DEFAULT CURRENT_TIMESTAMP';
            } else {
                [$phpLit, $sqlLit] = self::defaultLiteral($default, $type, $def, $len, $p, $s, $unsigned, $values);
                $chain .= "->default($phpLit)";
                $sql .= " DEFAULT $sqlLit";
            }
        }
        $comment = trim((string) ($in['comment'] ?? ''));
        if ($comment !== '') {
            if (mb_strlen($comment) > 255 || preg_match('/[\x00-\x1F\x7F]/', $comment)) {
                throw new SchemaChangeException('comment', 'Comment: max 255 characters, one line.');
            }
            $chain .= '->comment('.var_export($comment, true).')';
            $sql .= " COMMENT '".str_replace(['\\', "'"], ['\\\\', "''"], $comment)."'";
        }

        $sqls = [];
        $warnings = [];
        $ixList = [];
        if ($wantIndex || $wantUnique) {
            if (! $def['index']) {
                throw new SchemaChangeException('index_type', "A $type column cannot be indexed from here.");
            }
            if (! $newTable && $wantUnique && ! (($nullable && ! $hasDefault) || (int) ($schema['rows'] ?? 0) <= 1)) {
                throw new SchemaChangeException('index_type', 'Unique needs a nullable column without a default (existing rows would all get the same value).');
            }
            foreach (array_filter(['index' => $wantIndex, 'unique' => $wantUnique]) as $kind => $_) {
                $name = self::indexName($table, [$col], $kind === 'unique');
                if (isset($schema['indexes'][$name])) {
                    throw new SchemaChangeException('index_type', "Index name $name is already taken.");
                }
                $ixList[] = [$kind, $name];
                $sqls[] = 'ALTER TABLE `'.$table.'` ADD '.($kind === 'unique' ? 'UNIQUE ' : '').'INDEX `'.$name.'` (`'.$col.'`)';
            }
            if ($wantUnique) {
                $warnings[] = 'Unique: a later insert of the same value fails. NULLs are allowed more than once.';
            }
            if ($wantIndex && $wantUnique) {
                $warnings[] = 'A UNIQUE index already works as a normal index too, so having both is redundant (it costs extra write time and space).';
            }
        }

        $ixLabel = ($wantIndex ? ', index' : '').($wantUnique ? ', unique' : '');

        return [
            'col' => $col, 'chain' => $chain, 'sqlDef' => $sql, 'sqlType' => $sqlType, 'unsigned' => $unsigned, 'nullable' => $nullable,
            'indexes' => $ixList, 'indexSql' => $sqls, 'ixLabel' => $ixLabel, 'warnings' => $warnings,
        ];
    }

    /** Names a UI-created table may not take: the framework / app core tables of the central database. */
    private const SYSTEM_TABLES = [
        'users', 'migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens',
        'roles', 'permissions', 'companies', 'menu_items', 'modes', 'app_settings',
    ];

    public const MAX_NEW_COLUMNS = 30;

    private static function createTable(array $in, string $table, array $schema): array
    {
        if (in_array($table, self::SYSTEM_TABLES, true) || in_array($table, self::RESERVED, true) || str_starts_with($table, 'sqlite_')) {
            throw new SchemaChangeException('table', "\"$table\" is a reserved or system table name. Pick another one.");
        }
        if (! empty($schema['exists'])) {
            throw new SchemaChangeException('table', "Table \"$table\" already exists.");
        }

        $rows = array_values((array) ($in['columns'] ?? []));
        if (! $rows || count($rows) > self::MAX_NEW_COLUMNS) {
            throw new SchemaChangeException('columns', 'Add 1 to '.self::MAX_NEW_COLUMNS.' columns.');
        }

        $timestamps = filter_var($in['timestamps'] ?? false, FILTER_VALIDATE_BOOL);
        $soft = filter_var($in['soft_deletes'] ?? false, FILTER_VALIDATE_BOOL);

        $seen = [];
        $chains = [];
        $defs = ['`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT'];
        $indexCalls = [];
        $indexDefs = [];
        $warnings = ['A new table is empty. Removing it later needs a developer migration.'];
        foreach ($rows as $i => $row) {
            if (! is_array($row)) {
                throw new SchemaChangeException('columns', 'Column '.($i + 1).' is not valid.');
            }
            try {
                $s = self::columnSpec($row, $table, ['columns' => $seen, 'indexes' => []], true);
            } catch (SchemaChangeException $e) {
                throw new SchemaChangeException('columns', 'Column '.($i + 1).': '.$e->getMessage());
            }
            $seen[$s['col']] = true;
            $chains[] = '            '.$s['chain'].';';
            $defs[] = $s['sqlDef'];
            foreach ($s['indexes'] as [$kind, $name]) {
                $indexCalls[] = '            $table->'.$kind.'(['.var_export($s['col'], true).'], '.var_export($name, true).');';
                $indexDefs[] = ($kind === 'unique' ? 'UNIQUE ' : '').'KEY `'.$name.'` (`'.$s['col'].'`)';
            }
            foreach ($s['warnings'] as $w) {
                $warnings[] = 'Column '.($i + 1).': '.$w;
            }
        }
        if ($timestamps) {
            $defs[] = '`created_at` TIMESTAMP NULL';
            $defs[] = '`updated_at` TIMESTAMP NULL';
        }
        if ($soft) {
            $defs[] = '`deleted_at` TIMESTAMP NULL';
        }
        $defs[] = 'PRIMARY KEY (`id`)';
        $defs = array_merge($defs, $indexDefs);

        $body = "            \$table->id();\n".implode("\n", $chains)."\n"
            .($timestamps ? "            \$table->timestamps();\n" : '')
            .($soft ? "            \$table->softDeletes();\n" : '')
            .($indexCalls ? implode("\n", $indexCalls)."\n" : '');
        $t = var_export($table, true);

        return [
            'slug' => "ui_create_table_$table",
            'summary' => "Create table $table (".count($rows).' column'.(count($rows) === 1 ? '' : 's').', id'.($timestamps ? ', timestamps' : '').($soft ? ', soft deletes' : '').').',
            'whole' => "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Schema;\n\n"
                .'{HEADER}'."\nreturn new class extends Migration\n{\n"
                ."    public function up(): void\n    {\n        \$schema = Schema::connection(\$this->getConnection());\n"
                ."        if (\$schema->hasTable($t)) {\n            return;\n        }\n\n"
                ."        \$schema->create($t, function (Blueprint \$table) {\n".$body."        });\n    }\n\n"
                ."    public function down(): void\n    {\n        \$schema = Schema::connection(\$this->getConnection());\n"
                ."        // A table that holds data is never dropped here.\n"
                ."        if (\$schema->hasTable($t) && ! DB::connection(\$this->getConnection())->table($t)->exists()) {\n            \$schema->drop($t);\n        }\n    }\n};\n",
            'sql' => ['CREATE TABLE `'.$table."` (\n  ".implode(",\n  ", $defs)."\n)"],
            'warnings' => $warnings,
        ];
    }

    private static function addIndex(array $in, string $table, array $schema): array
    {
        $cols = array_values((array) ($in['columns'] ?? []));
        if (! $cols || count($cols) > 4) {
            throw new SchemaChangeException('columns', 'Pick 1 to 4 columns for the index.');
        }
        foreach ($cols as $c) {
            self::ident((string) $c, 'columns', 40);
            if (! isset($schema['columns'][$c])) {
                throw new SchemaChangeException('columns', "Column \"$c\" does not exist in $table.");
            }
            if (preg_match('/text|blob|json/i', (string) $schema['columns'][$c]['type'])) {
                throw new SchemaChangeException('columns', "\"$c\" is a text/blob/json column and cannot be indexed from here.");
            }
        }
        if (count(array_unique($cols)) !== count($cols)) {
            throw new SchemaChangeException('columns', 'A column is listed twice.');
        }
        $unique = filter_var($in['unique'] ?? false, FILTER_VALIDATE_BOOL);

        foreach ($schema['indexes'] ?? [] as $name => $ix) {
            if (($ix['columns'] ?? []) === $cols) {
                throw new SchemaChangeException('columns', "An index on these columns already exists ($name).");
            }
        }
        $name = self::indexName($table, $cols, $unique);
        if (isset($schema['indexes'][$name])) {
            throw new SchemaChangeException('columns', "Index name $name is already taken.");
        }

        // The caller counts duplicate value groups for a UNIQUE index (see SchemaInspector::duplicateGroups):
        // int = found/not found, null = the check ran out of time, key missing = not checked.
        $warnings = [];
        if ($unique) {
            if (! array_key_exists('duplicates', $schema)) {
                $warnings[] = 'A unique index fails if the table already holds duplicate values in these columns.';
            } elseif ($schema['duplicates'] === null) {
                $warnings[] = 'Could not check for duplicates within 10 seconds: the unique index fails if any exist.';
            } elseif ((int) $schema['duplicates'] > 0) {
                throw new SchemaChangeException('columns', (int) $schema['duplicates'].' duplicate value group(s) (at least) in these columns: fix the data first, a unique index cannot be created.');
            } else {
                $warnings[] = 'No duplicates found right now. A later insert of the same value will fail.';
            }
        }

        $colsPhp = '['.implode(', ', array_map(fn ($c) => var_export($c, true), $cols)).']';
        $t = var_export($table, true);
        $n = var_export($name, true);
        $method = $unique ? 'unique' : 'index';
        $sql = 'ALTER TABLE `'.$table.'` ADD '.($unique ? 'UNIQUE ' : '').'INDEX `'.$name.'` (`'.implode('`, `', $cols).'`)';

        return [
            'slug' => "ui_add_index_{$table}_".implode('_', $cols),
            'summary' => 'Add '.($unique ? 'unique ' : '')."index $name on $table(".implode(', ', $cols).').',
            'up' => "        if (! \$schema->hasIndex($t, $n)) {\n            \$schema->table($t, function (Blueprint \$table) {\n                \$table->$method($colsPhp, $n);\n            });\n        }\n",
            'down' => "        if (\$schema->hasIndex($t, $n)) {\n            \$schema->table($t, function (Blueprint \$table) {\n                \$table->dropIndex($n);\n            });\n        }\n",
            'sql' => [$sql],
            'warnings' => $warnings,
        ];
    }

    private static function dropIndex(array $in, string $table, array $schema): array
    {
        $name = (string) ($in['index'] ?? '');
        self::ident($name, 'index', 64);
        $ix = $schema['indexes'][$name] ?? null;
        if (! $ix) {
            throw new SchemaChangeException('index', "Index \"$name\" does not exist on $table.");
        }
        if (! empty($ix['primary']) || strtoupper($name) === 'PRIMARY') {
            throw new SchemaChangeException('index', 'The primary key cannot be dropped from the UI.');
        }
        $first = $ix['columns'][0] ?? null;
        if ($first !== null && in_array($first, $schema['fk_columns'] ?? [], true)) {
            throw new SchemaChangeException('index', "\"$name\" is used by a foreign key and cannot be dropped from the UI.");
        }
        if (! filter_var($in['confirm'] ?? false, FILTER_VALIDATE_BOOL)) {
            throw new SchemaChangeException('confirm', 'Confirm that dropping this index is intended (queries may get slower).');
        }
        // A UNIQUE index is a data rule, not only a speed-up: the index name must be typed to drop it.
        $isUnique = ! empty($ix['unique']);
        if ($isUnique && trim((string) ($in['confirm_name'] ?? '')) !== $name) {
            throw new SchemaChangeException('confirm_name', "Type the index name ($name) to confirm dropping a UNIQUE index.");
        }

        $t = var_export($table, true);
        $n = var_export($name, true);
        $colsPhp = '['.implode(', ', array_map(fn ($c) => var_export($c, true), $ix['columns'])).']';
        $method = $isUnique ? 'unique' : 'index';

        return [
            'slug' => "ui_drop_index_{$name}_on_$table",
            'summary' => "Drop index $name on $table(".implode(', ', $ix['columns']).').',
            'up' => "        if (\$schema->hasIndex($t, $n)) {\n            \$schema->table($t, function (Blueprint \$table) {\n                \$table->dropIndex($n);\n            });\n        }\n",
            'down' => "        if (! \$schema->hasIndex($t, $n)) {\n            \$schema->table($t, function (Blueprint \$table) {\n                \$table->$method($colsPhp, $n);\n            });\n        }\n",
            'sql' => ['ALTER TABLE `'.$table.'` DROP INDEX `'.$name.'`'],
            'warnings' => array_merge(['Queries that relied on this index can become slow.'], $isUnique ? ['Dropping a UNIQUE index removes the uniqueness rule: duplicate values can be inserted afterwards.'] : []),
        ];
    }

    private static function widenType(array $in, string $table, array $schema): array
    {
        $col = (string) ($in['column'] ?? '');
        self::ident($col, 'column', 40);
        $cur = $schema['columns'][$col] ?? null;
        if (! $cur) {
            throw new SchemaChangeException('column', "Column \"$col\" does not exist in $table.");
        }
        if (trim((string) ($cur['extra'] ?? '')) !== '') {
            throw new SchemaChangeException('column', "\"$col\" is auto-increment or generated: change it with a developer migration.");
        }
        $curType = strtolower(trim((string) $cur['type']));
        $to = (string) ($in['to'] ?? '');

        if (preg_match('/^varchar\((\d+)\)$/', $curType, $m)) {
            if ($to === 'text') {
                $new = 'text';
            } elseif ($to === 'varchar') {
                $len = self::int($in['length'] ?? 0, 'length', 1, 255);
                if ($len <= (int) $m[1]) {
                    throw new SchemaChangeException('length', "New length must be bigger than the current varchar({$m[1]}).");
                }
                $new = "varchar($len)";
            } else {
                throw new SchemaChangeException('to', 'A varchar column can only grow to a longer varchar or to text.');
            }
        } elseif (preg_match('/^(tinyint|smallint|mediumint|int|bigint)(?:\(\d+\))?( unsigned)?$/', $curType, $m)) {
            $target = in_array($to, ['int', 'bigint'], true) ? $to : null;
            if ($target === null) {
                throw new SchemaChangeException('to', 'An integer column can only grow to int or bigint.');
            }
            if (self::INT_ORDER[$target] <= self::INT_ORDER[$m[1]]) {
                throw new SchemaChangeException('to', "That is not wider than the current {$m[1]}.");
            }
            $new = $target.($m[2] ?? '');
        } elseif (preg_match('/^decimal\((\d+),(\d+)\)( unsigned)?$/', $curType, $m)) {
            if ($to !== 'decimal') {
                throw new SchemaChangeException('to', 'A decimal column can only get a bigger precision.');
            }
            $p = self::int($in['precision'] ?? 0, 'precision', 1, 38);
            if ($p <= (int) $m[1]) {
                throw new SchemaChangeException('precision', "New precision must be bigger than the current decimal({$m[1]},{$m[2]}).");
            }
            $new = "decimal($p,{$m[2]})".($m[3] ?? '');
        } else {
            throw new SchemaChangeException('column', "A $curType column cannot be widened from the UI. Use a developer migration.");
        }

        $modify = self::modifySql($table, $col, $new, $cur);
        $undo = self::modifySql($table, $col, $curType, $cur);
        $t = var_export($table, true);
        $c = var_export($col, true);

        return [
            'slug' => "ui_widen_{$col}_on_$table",
            'summary' => "Widen $table.$col from $curType to $new.",
            'up' => "        if (\$schema->hasColumn($t, $c)) {\n            DB::connection(\$this->getConnection())->statement(".var_export($modify, true).");\n        }\n",
            'down' => "        // Going back to the narrower type fails if wider values were stored meanwhile.\n        if (\$schema->hasColumn($t, $c)) {\n            DB::connection(\$this->getConnection())->statement(".var_export($undo, true).");\n        }\n",
            'sql' => [$modify],
            'warnings' => str_starts_with($new, 'varchar') || $new === 'text' ? ['Growing a varchar past a length-prefix boundary (255 bytes) rebuilds the table: run it off-peak.'] : [],
        ];
    }

    // ------------------------------------------------------------------ helpers

    /** The full column definition is restated so nullability, default and comment survive the MODIFY. */
    private static function modifySql(string $table, string $col, string $type, array $cur): string
    {
        $sql = "ALTER TABLE `$table` MODIFY `$col` $type ".(! empty($cur['nullable']) ? 'NULL' : 'NOT NULL');
        $def = $cur['default'] ?? null;
        if ($def !== null && $def !== '') {
            if (preg_match('/^-?\d+(\.\d+)?$/', (string) $def)) {
                $sql .= " DEFAULT $def";
            } elseif (preg_match('/[\\\\\x00-\x1F\x7F]/', (string) $def)) {
                throw new SchemaChangeException('column', 'This column has an unusual default value: change it with a developer migration.');
            } else {
                $sql .= " DEFAULT '".str_replace("'", "''", (string) $def)."'";
            }
        }
        $comment = (string) ($cur['comment'] ?? '');
        if ($comment !== '') {
            if (preg_match('/[\\\\\x00-\x1F\x7F]/', $comment)) {
                throw new SchemaChangeException('column', 'This column has an unusual comment: change it with a developer migration.');
            }
            $sql .= " COMMENT '".str_replace("'", "''", $comment)."'";
        }

        return $sql;
    }

    /**
     * Checks a default value for the column type and returns it as a PHP literal and an SQL literal.
     *
     * @param  list<string>  $values  enum/set members
     * @return array{0:string,1:string}
     */
    private static function defaultLiteral(string $raw, string $type, array $def, int $len, int $p, int $s, bool $unsigned, array $values): array
    {
        $quote = fn (string $v) => "'".str_replace(['\\', "'"], ['\\\\', "''"], $v)."'";

        switch ($def['kind']) {
            case 'char':
                if (mb_strlen($raw) > $len || preg_match('/[\x00-\x1F\x7F]/', $raw)) {
                    throw new SchemaChangeException('default', "Default must be one line and at most $len characters.");
                }

                return [var_export($raw, true), $quote($raw)];
            case 'enum':
                if (! in_array($raw, $values, true)) {
                    throw new SchemaChangeException('default', 'Default must be one of the enum values.');
                }

                return [var_export($raw, true), $quote($raw)];
            case 'int':
                [$min, $max, $umax] = $def['range'];
                if (! preg_match('/^-?\d{1,18}$/', $raw) || (int) $raw < ($unsigned ? 0 : $min) || (int) $raw > ($unsigned ? $umax : $max)) {
                    throw new SchemaChangeException('default', 'Default must be a whole number inside the range of '.$type.($unsigned ? ' unsigned' : '').'.');
                }

                return [(string) (int) $raw, (string) (int) $raw];
            case 'float':
                if (! preg_match('/^-?\d+(\.\d+)?$/', $raw)) {
                    throw new SchemaChangeException('default', 'Default must be a number.');
                }

                return [var_export($raw, true), $raw];
            case 'bool':
                $v = filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
                if ($v === null) {
                    throw new SchemaChangeException('default', 'Default must be 0/1 or true/false.');
                }

                return [$v ? 'true' : 'false', $v ? '1' : '0'];
            case 'decimal':
                if (! preg_match('/^-?\d+(\.\d+)?$/', $raw) || ($unsigned && str_starts_with($raw, '-'))) {
                    throw new SchemaChangeException('default', 'Default must be a number'.($unsigned ? ' (not negative)' : '').'.');
                }
                [$whole, $frac] = array_pad(explode('.', ltrim($raw, '-'), 2), 2, '');
                if (strlen(ltrim($whole, '0')) > $p - $s || strlen($frac) > $s) {
                    throw new SchemaChangeException('default', "Default does not fit decimal($p,$s).");
                }

                return [var_export($raw, true), $raw];
        }

        throw new SchemaChangeException('default', 'No default for this type.');
    }

    /** "a, b, c" => ['a','b','c']: 1 to 64 distinct values, each 1 to 64 safe characters (enum / set members). */
    private static function enumValues(string $raw): array
    {
        $values = array_values(array_filter(array_map('trim', explode(',', $raw)), fn ($v) => $v !== ''));
        if (! $values || count($values) > 64) {
            throw new SchemaChangeException('values', 'Enter 1 to 64 values separated by commas.');
        }
        foreach ($values as $v) {
            if (strlen($v) > 64 || ! preg_match('/^[A-Za-z0-9 _.\-]+$/', $v)) {
                throw new SchemaChangeException('values', "\"$v\": use letters, digits, space, underscore, dot or dash only (max 64 characters).");
            }
        }
        if (count(array_unique($values)) !== count($values)) {
            throw new SchemaChangeException('values', 'A value is listed twice.');
        }

        return $values;
    }

    private static function decimalSpec(array $in): array
    {
        $p = self::int($in['precision'] ?? 12, 'precision', 1, 38);
        $s = self::int($in['scale'] ?? 2, 'scale', 0, 30);
        if ($s > $p) {
            throw new SchemaChangeException('scale', 'Scale cannot be bigger than precision.');
        }

        return [$p, $s];
    }

    private static function int(mixed $v, string $field, int $min, int $max): int
    {
        if (! is_numeric($v) || (int) $v != $v || (int) $v < $min || (int) $v > $max) {
            throw new SchemaChangeException($field, "Enter a whole number from $min to $max.");
        }

        return (int) $v;
    }

    private static function ident(string $v, string $field, int $max): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]*$/', $v) || strlen($v) > $max || ($field === 'column' && strlen($v) < 2)) {
            throw new SchemaChangeException($field, 'Use lowercase letters, digits and underscore only, starting with a letter (max '.$max.' characters).');
        }
    }

    public static function indexName(string $table, array $cols, bool $unique): string
    {
        $name = ($unique ? 'uniq_' : 'idx_').$table.'_'.implode('_', $cols);

        return strlen($name) <= 64 ? $name : substr($name, 0, 55).'_'.substr(hash('crc32b', $name), 0, 8);
    }
}
