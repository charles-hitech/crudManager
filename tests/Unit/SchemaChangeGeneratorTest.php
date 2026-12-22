<?php

namespace Tests\Unit;

use Modules\Settings\Services\SchemaChangeException;
use Modules\Settings\Services\SchemaChangeGenerator as G;
use PHPUnit\Framework\TestCase;

class SchemaChangeGeneratorTest extends TestCase
{
    private function schema(array $over = []): array
    {
        return $over + [
            'columns' => [
                'id' => ['type' => 'bigint unsigned', 'nullable' => false, 'default' => null, 'extra' => 'auto_increment', 'comment' => ''],
                'name' => ['type' => 'varchar(100)', 'nullable' => true, 'default' => null, 'extra' => '', 'comment' => 'Display name'],
                'qty' => ['type' => 'int', 'nullable' => false, 'default' => '0', 'extra' => '', 'comment' => ''],
                'price' => ['type' => 'decimal(10,2)', 'nullable' => true, 'default' => null, 'extra' => '', 'comment' => ''],
                'body' => ['type' => 'text', 'nullable' => true, 'default' => null, 'extra' => '', 'comment' => ''],
                'shop_id' => ['type' => 'bigint unsigned', 'nullable' => false, 'default' => null, 'extra' => '', 'comment' => ''],
            ],
            'indexes' => [
                'PRIMARY' => ['columns' => ['id'], 'unique' => true, 'primary' => true],
                'idx_t_shop' => ['columns' => ['shop_id'], 'unique' => false, 'primary' => false],
                'idx_t_name' => ['columns' => ['name'], 'unique' => false, 'primary' => false],
            ],
            'fk_columns' => ['shop_id'],
            'rows' => 10,
        ];
    }

    private function build(array $in, ?array $schema = null): array
    {
        return G::build($in + ['table' => 't'], $schema ?? $this->schema(), 'tester', '2026-12-08 10:00');
    }

    private function rejects(string $field, array $in, ?array $schema = null): void
    {
        try {
            $this->build($in, $schema);
        } catch (SchemaChangeException $e) {
            $this->assertSame($field, $e->field, $e->getMessage());

            return;
        }
        $this->fail('Expected a SchemaChangeException on '.$field);
    }

    public function test_add_nullable_column_builds_a_guarded_migration(): void
    {
        $b = $this->build(['operation' => 'add_column', 'column' => 'notes', 'type' => 'varchar', 'length' => 120, 'nullable' => true, 'comment' => "It's a note"]);

        $this->assertStringContainsString("\$table->string('notes', 120)->nullable()->comment('It\\'s a note');", $b['php']);
        $this->assertStringContainsString("hasColumn('t', 'notes')", $b['php']);
        $this->assertStringContainsString("dropColumn('notes')", $b['php']);
        $this->assertSame('ALTER TABLE `t` ADD `notes` varchar(120) NULL COMMENT \'It\'\'s a note\'', $b['sql'][0]);
        $this->assertFalse($b['destructive']);
    }

    public function test_generated_php_is_valid_syntax(): void
    {
        foreach ([
            ['operation' => 'add_column', 'column' => 'flag', 'type' => 'boolean', 'nullable' => false, 'default' => '1'],
            ['operation' => 'add_index', 'columns' => ['qty', 'name'], 'unique' => false],
            ['operation' => 'drop_index', 'index' => 'idx_t_name', 'confirm' => true],
            ['operation' => 'widen_type', 'column' => 'name', 'to' => 'varchar', 'length' => 200],
            ['operation' => 'widen_type', 'column' => 'qty', 'to' => 'bigint'],
        ] as $in) {
            $file = tempnam(sys_get_temp_dir(), 'mig').'.php';
            file_put_contents($file, $this->build($in)['php']);
            exec('php -l '.escapeshellarg($file).' 2>&1', $out, $code);
            unlink($file);
            $this->assertSame(0, $code, implode("\n", $out ?? []));
        }
    }

    public function test_add_column_rules(): void
    {
        $this->rejects('column', ['operation' => 'add_column', 'column' => 'Notes; DROP', 'type' => 'varchar', 'nullable' => true]);
        $this->rejects('column', ['operation' => 'add_column', 'column' => 'select', 'type' => 'varchar', 'nullable' => true]);
        $this->rejects('column', ['operation' => 'add_column', 'column' => 'name', 'type' => 'varchar', 'nullable' => true]);
        $this->rejects('type', ['operation' => 'add_column', 'column' => 'x1', 'type' => 'blob', 'nullable' => true]);
        $this->rejects('nullable', ['operation' => 'add_column', 'column' => 'x1', 'type' => 'varchar', 'nullable' => false]);
        $this->rejects('nullable', ['operation' => 'add_column', 'column' => 'x1', 'type' => 'json', 'nullable' => false]);
        $this->rejects('default', ['operation' => 'add_column', 'column' => 'x1', 'type' => 'json', 'nullable' => true, 'default' => '{}']);
        $this->rejects('default', ['operation' => 'add_column', 'column' => 'x1', 'type' => 'text', 'nullable' => true, 'default' => 'a']);
        $this->rejects('default', ['operation' => 'add_column', 'column' => 'x1', 'type' => 'int', 'nullable' => true, 'default' => '1; DROP']);
        $this->rejects('default', ['operation' => 'add_column', 'column' => 'x1', 'type' => 'decimal', 'precision' => 5, 'scale' => 2, 'nullable' => true, 'default' => '12345.5']);
        $this->rejects('length', ['operation' => 'add_column', 'column' => 'x1', 'type' => 'varchar', 'length' => 999, 'nullable' => true]);
        $this->rejects('table', ['operation' => 'add_column', 'column' => 'x1', 'type' => 'varchar', 'nullable' => true, 'table' => 'T; DROP']);
    }

    public function test_every_catalog_type_builds_valid_php(): void
    {
        foreach (G::catalog() as $t) {
            $in = ['operation' => 'add_column', 'column' => 'col_x', 'type' => $t['value'], 'nullable' => true, 'length' => 50, 'precision' => 10, 'scale' => 2, 'values' => 'a, b, c'];
            $file = tempnam(sys_get_temp_dir(), 'mig').'.php';
            file_put_contents($file, $this->build($in)['php']);
            exec('php -l '.escapeshellarg($file).' 2>&1', $out, $code);
            unlink($file);
            $this->assertSame(0, $code, $t['value'].': '.implode("\n", $out ?? []));
        }
    }

    public function test_type_parameters_and_blueprint_methods(): void
    {
        $this->assertStringContainsString("\$table->tinyInteger('c1')->unsigned()->nullable()", $this->build(['operation' => 'add_column', 'column' => 'c1', 'type' => 'tinyint', 'unsigned' => true, 'nullable' => true])['php']);
        $this->assertStringContainsString("\$table->float('c1', 24)", $this->build(['operation' => 'add_column', 'column' => 'c1', 'type' => 'float', 'nullable' => true])['php']);
        $this->assertStringContainsString("\$table->mediumText('c1')", $this->build(['operation' => 'add_column', 'column' => 'c1', 'type' => 'mediumtext', 'nullable' => true])['php']);
        $e = $this->build(['operation' => 'add_column', 'column' => 'c1', 'type' => 'enum', 'values' => 'open, closed', 'default' => 'open', 'nullable' => false]);
        $this->assertStringContainsString("\$table->enum('c1', ['open', 'closed'])->default('open')", $e['php']);
        $this->assertSame("ALTER TABLE `t` ADD `c1` enum('open','closed') NOT NULL DEFAULT 'open'", $e['sql'][0]);
        $ts = $this->build(['operation' => 'add_column', 'column' => 'seen_at', 'type' => 'timestamp', 'nullable' => false, 'default' => 'current_timestamp']);
        $this->assertStringContainsString('->useCurrent()', $ts['php']);
    }

    public function test_type_specific_rules(): void
    {
        $base = ['operation' => 'add_column', 'column' => 'c1', 'nullable' => true];
        $this->rejects('unsigned', $base + ['type' => 'varchar', 'unsigned' => true]);
        $this->rejects('unsigned', $base + ['type' => 'float', 'unsigned' => true]);
        $this->rejects('default', $base + ['type' => 'tinyint', 'default' => '300']);
        $this->rejects('default', $base + ['type' => 'tinyint', 'default' => '-1', 'unsigned' => true]);
        $this->rejects('default', $base + ['type' => 'enum', 'values' => 'a,b', 'default' => 'z']);
        $this->rejects('default', $base + ['type' => 'timestamp', 'default' => '2020-01-01']);
        $this->rejects('default', $base + ['type' => 'date', 'default' => '2020-01-01']);
        $this->rejects('default', $base + ['type' => 'set', 'values' => 'a,b', 'default' => 'a']);
        $this->rejects('nullable', ['nullable' => false, 'default' => ''] + $base + ['type' => 'date']);
        $this->rejects('values', $base + ['type' => 'enum', 'values' => '']);
        $this->rejects('values', $base + ['type' => 'enum', 'values' => "a', 'b"]);
        $this->rejects('values', $base + ['type' => 'enum', 'values' => 'a, a']);
        $this->rejects('length', $base + ['type' => 'char', 'length' => 300]);
    }

    public function test_index_option_on_add_column(): void
    {
        $b = $this->build(['operation' => 'add_column', 'column' => 'code', 'type' => 'varchar', 'length' => 20, 'nullable' => true, 'col_unique' => true]);
        $this->assertStringContainsString("->unique(['code'], 'uniq_t_code')", $b['php']);
        $this->assertSame('ALTER TABLE `t` ADD UNIQUE INDEX `uniq_t_code` (`code`)', $b['sql'][1]);
        $this->assertStringContainsString("dropIndex('uniq_t_code')", $b['php']); // down() drops the index first
        $this->assertStringContainsString("->index(['flag'], 'idx_t_flag')", $this->build(['operation' => 'add_column', 'column' => 'flag', 'type' => 'tinyint', 'nullable' => false, 'default' => '0', 'col_index' => true])['php']);

        // Existing rows would all get the same default: unique fails.
        $this->rejects('index_type', ['operation' => 'add_column', 'column' => 'code', 'type' => 'varchar', 'nullable' => false, 'default' => 'x', 'col_unique' => true]);
        $this->rejects('index_type', ['operation' => 'add_column', 'column' => 'note', 'type' => 'text', 'nullable' => true, 'col_index' => true]);

        // INDEX and UNIQUE together are allowed (with a redundancy warning).
        $both = $this->build(['operation' => 'add_column', 'column' => 'code', 'type' => 'varchar', 'nullable' => true, 'col_index' => true, 'col_unique' => true]);
        $this->assertCount(3, $both['sql']);
        $this->assertStringContainsString("->index(['code'], 'idx_t_code')", $both['php']);
        $this->assertStringContainsString("->unique(['code'], 'uniq_t_code')", $both['php']);
        $this->assertStringContainsString('redundant', implode(' ', $both['warnings']));
    }

    public function test_add_index_rules_and_name(): void
    {
        $b = $this->build(['operation' => 'add_index', 'columns' => ['qty', 'price'], 'unique' => true]);
        $this->assertStringContainsString("'uniq_t_qty_price'", $b['php']);
        $this->assertNotEmpty($b['warnings']);

        $this->rejects('columns', ['operation' => 'add_index', 'columns' => ['nope']]);
        $this->rejects('columns', ['operation' => 'add_index', 'columns' => ['body']]);
        $this->rejects('columns', ['operation' => 'add_index', 'columns' => ['name']]); // same columns as idx_t_name
        $this->rejects('columns', ['operation' => 'add_index', 'columns' => []]);
        $this->assertLessThanOrEqual(64, strlen(G::indexName('t', array_fill(0, 4, str_repeat('c', 30)), false)));
    }

    public function test_drop_index_rules(): void
    {
        $b = $this->build(['operation' => 'drop_index', 'index' => 'idx_t_name', 'confirm' => true]);
        $this->assertTrue($b['destructive']);
        $this->assertStringContainsString("\$table->index(['name'], 'idx_t_name')", $b['php']); // down() recreates it

        $this->rejects('index', ['operation' => 'drop_index', 'index' => 'PRIMARY', 'confirm' => true]);
        $this->rejects('index', ['operation' => 'drop_index', 'index' => 'idx_t_shop', 'confirm' => true]); // foreign key column
        $this->rejects('index', ['operation' => 'drop_index', 'index' => 'missing', 'confirm' => true]);
        $this->rejects('confirm', ['operation' => 'drop_index', 'index' => 'idx_t_name']);
    }

    public function test_widen_type_keeps_nullability_default_and_comment(): void
    {
        $b = $this->build(['operation' => 'widen_type', 'column' => 'name', 'to' => 'varchar', 'length' => 200]);
        $this->assertSame("ALTER TABLE `t` MODIFY `name` varchar(200) NULL COMMENT 'Display name'", $b['sql'][0]);
        $this->assertStringContainsString('MODIFY `name` varchar(100) NULL', $b['php']); // down()

        $q = $this->build(['operation' => 'widen_type', 'column' => 'qty', 'to' => 'bigint']);
        $this->assertSame('ALTER TABLE `t` MODIFY `qty` bigint NOT NULL DEFAULT 0', $q['sql'][0]);

        $d = $this->build(['operation' => 'widen_type', 'column' => 'price', 'to' => 'decimal', 'precision' => 14]);
        $this->assertStringContainsString('decimal(14,2) NULL', $d['sql'][0]);
    }

    public function test_narrowing_and_unsupported_widening_is_refused(): void
    {
        $this->rejects('length', ['operation' => 'widen_type', 'column' => 'name', 'to' => 'varchar', 'length' => 50]);
        $this->rejects('length', ['operation' => 'widen_type', 'column' => 'name', 'to' => 'varchar', 'length' => 100]);
        $this->rejects('to', ['operation' => 'widen_type', 'column' => 'qty', 'to' => 'int']);
        $this->rejects('to', ['operation' => 'widen_type', 'column' => 'name', 'to' => 'int']);
        $this->rejects('precision', ['operation' => 'widen_type', 'column' => 'price', 'to' => 'decimal', 'precision' => 8]);
        $this->rejects('column', ['operation' => 'widen_type', 'column' => 'id', 'to' => 'bigint']); // auto_increment
        $this->rejects('column', ['operation' => 'widen_type', 'column' => 'body', 'to' => 'text']);
        $this->rejects('column', ['operation' => 'widen_type', 'column' => 'ghost', 'to' => 'text']);
    }

    public function test_unique_index_uses_the_duplicate_count(): void
    {
        $in = ['operation' => 'add_index', 'columns' => ['qty'], 'unique' => true];

        $this->rejects('columns', $in, $this->schema(['duplicates' => 3]));

        $none = $this->build($in, $this->schema(['duplicates' => 0]));
        $this->assertStringContainsString('No duplicates found', implode(' ', $none['warnings']));

        $timedOut = $this->build($in, $this->schema(['duplicates' => null]));
        $this->assertStringContainsString('Could not check for duplicates', implode(' ', $timedOut['warnings']));

        // Not checked at all (key missing) keeps the generic warning; a normal index never needs the count.
        $this->assertStringContainsString('fails if the table already holds duplicate', implode(' ', $this->build($in)['warnings']));
        $this->assertSame([], $this->build(['operation' => 'add_index', 'columns' => ['qty']], $this->schema(['duplicates' => 9]))['warnings']);
    }

    public function test_dropping_a_unique_index_needs_the_name_typed(): void
    {
        $schema = $this->schema();
        $schema['indexes']['uniq_t_name'] = ['columns' => ['name'], 'unique' => true, 'primary' => false];
        $drop = ['operation' => 'drop_index', 'index' => 'uniq_t_name', 'confirm' => true];

        $this->rejects('confirm_name', $drop, $schema);
        $this->rejects('confirm_name', $drop + ['confirm_name' => 'wrong'], $schema);

        $b = $this->build($drop + ['confirm_name' => ' uniq_t_name '], $schema);
        $this->assertStringContainsString('uniqueness rule', implode(' ', $b['warnings']));
        $this->assertStringContainsString("->unique(['name'], 'uniq_t_name')", $b['php']); // down() puts the rule back

        // A normal index only needs the checkbox, and has no uniqueness warning.
        $plain = $this->build(['operation' => 'drop_index', 'index' => 'idx_t_name', 'confirm' => true]);
        $this->assertStringNotContainsString('uniqueness', implode(' ', $plain['warnings']));
    }

    public function test_unknown_operation_and_big_table_warning(): void
    {
        $this->rejects('operation', ['operation' => 'drop_column', 'column' => 'name']);

        $b = $this->build(['operation' => 'add_index', 'columns' => ['qty'], '_big_rows' => 5], $this->schema(['rows' => 50]));
        $this->assertStringContainsString('lock the table', implode(' ', $b['warnings']));
    }

    // ------------------------------------------------------------------ create table

    private function newTable(array $over = []): array
    {
        return $over + ['operation' => 'create_table', 'table' => 'ui_demo_items', 'timestamps' => true, 'columns' => [
            ['column' => 'name', 'type' => 'varchar', 'length' => 100, 'nullable' => true, 'col_index' => true],
            ['column' => 'qty', 'type' => 'int', 'unsigned' => true, 'nullable' => false, 'default' => '0'],
            ['column' => 'code', 'type' => 'varchar', 'length' => 30, 'nullable' => false, 'col_unique' => true], // no default: fine on an empty table
            ['column' => 'price', 'type' => 'decimal', 'precision' => 12, 'scale' => 2, 'nullable' => true],
        ]];
    }

    private function buildNew(array $in): array
    {
        return G::build($in, ['exists' => false, 'columns' => [], 'indexes' => [], 'rows' => 0], 'tester', '2026-12-09 10:00');
    }

    private function rejectsNew(string $field, array $in, bool $exists = false): void
    {
        try {
            G::build($in, ['exists' => $exists, 'columns' => [], 'indexes' => [], 'rows' => 0], 'tester', '2026-12-09 10:00');
        } catch (SchemaChangeException $e) {
            $this->assertSame($field, $e->field, $e->getMessage());

            return;
        }
        $this->fail('Expected a SchemaChangeException on '.$field);
    }

    public function test_create_table_builds_a_guarded_migration_with_valid_php(): void
    {
        $b = $this->buildNew($this->newTable(['soft_deletes' => true]));

        $this->assertSame('ui_create_table_ui_demo_items', $b['slug']);
        $this->assertFalse($b['destructive']);
        $php = $b['php'];
        $this->assertStringContainsString("hasTable('ui_demo_items')", $php);
        $this->assertStringContainsString('$table->id();', $php);
        $this->assertStringContainsString("\$table->string('name', 100)->nullable();", $php);
        $this->assertStringContainsString("\$table->integer('qty')->unsigned()->default(0);", $php);
        $this->assertStringContainsString("\$table->decimal('price', 12, 2)->nullable();", $php);
        $this->assertStringContainsString("\$table->index(['name'], 'idx_ui_demo_items_name');", $php);
        $this->assertStringContainsString("\$table->unique(['code'], 'uniq_ui_demo_items_code');", $php);
        $this->assertStringContainsString('$table->timestamps();', $php);
        $this->assertStringContainsString('$table->softDeletes();', $php);
        $this->assertStringContainsString('->exists()', $php); // down() never drops a table that holds data
        $this->assertStringContainsString('CREATE TABLE `ui_demo_items`', $b['sql'][0]);
        $this->assertStringContainsString('PRIMARY KEY (`id`)', $b['sql'][0]);
        $this->assertStringContainsString('`created_at` TIMESTAMP NULL', $b['sql'][0]);

        $tmp = tempnam(sys_get_temp_dir(), 'mig').'.php';
        file_put_contents($tmp, $php);
        exec('php -l '.escapeshellarg($tmp), $out, $code);
        @unlink($tmp);
        $this->assertSame(0, $code, implode("\n", $out));
    }

    public function test_create_table_without_timestamps_has_none(): void
    {
        $b = $this->buildNew($this->newTable(['timestamps' => false]));
        $this->assertStringNotContainsString('timestamps()', $b['php']);
        $this->assertStringNotContainsString('softDeletes', $b['php']);
    }

    public function test_create_table_name_rules(): void
    {
        $this->rejectsNew('table', $this->newTable(['table' => 'Bad-Name']));
        $this->rejectsNew('table', $this->newTable(['table' => 'users']));
        $this->rejectsNew('table', $this->newTable(['table' => 'migrations']));
        $this->rejectsNew('table', $this->newTable(), true); // already exists
    }

    public function test_create_table_column_rules(): void
    {
        $this->rejectsNew('columns', $this->newTable(['columns' => []]));
        $this->rejectsNew('columns', $this->newTable(['columns' => array_fill(0, 31, ['column' => 'abc', 'type' => 'int'])]));
        $this->rejectsNew('columns', $this->newTable(['columns' => [['column' => 'id', 'type' => 'int']]])); // id is automatic
        $this->rejectsNew('columns', $this->newTable(['columns' => [['column' => 'created_at', 'type' => 'datetime']]])); // checkbox instead
        $this->rejectsNew('columns', $this->newTable(['columns' => [['column' => 'qty', 'type' => 'int'], ['column' => 'qty', 'type' => 'int']]])); // duplicate
        $this->rejectsNew('columns', $this->newTable(['columns' => [['column' => 'bio', 'type' => 'text', 'col_index' => true]]])); // text cannot be indexed
        $this->rejectsNew('columns', $this->newTable(['columns' => [['column' => 'x1', 'type' => 'nope']]]));
        $this->rejectsNew('columns', $this->newTable(['columns' => [['column' => 'tag', 'type' => 'int', 'default' => 'abc']]]));
        $this->rejectsNew('columns', $this->newTable(['columns' => ['not an array']]));

        try {
            $this->buildNew($this->newTable(['columns' => [['column' => 'ok_col', 'type' => 'int'], ['column' => 'id', 'type' => 'int']]]));
        } catch (SchemaChangeException $e) {
            $this->assertStringContainsString('Column 2', $e->getMessage()); // says which row
        }
    }

    public function test_add_column_output_is_unchanged_by_the_shared_column_rules(): void
    {
        $b = $this->build(['operation' => 'add_column', 'column' => 'notes', 'type' => 'varchar', 'length' => 100, 'nullable' => true, 'col_index' => true]);
        $this->assertSame('ALTER TABLE `t` ADD `notes` varchar(100) NULL', $b['sql'][0]);
        $this->assertSame('ALTER TABLE `t` ADD INDEX `idx_t_notes` (`notes`)', $b['sql'][1]);
        $this->rejects('nullable', ['operation' => 'add_column', 'column' => 'notes', 'type' => 'varchar', 'length' => 10, 'nullable' => false]); // still enforced on existing tables
    }

    // ------------------------------------------------------------------ add several columns at once

    public function test_add_several_columns_in_one_migration(): void
    {
        $b = $this->build(['operation' => 'add_column', 'columns' => [
            ['column' => 'notes', 'type' => 'varchar', 'length' => 100, 'nullable' => true, 'col_index' => true],
            ['column' => 'score', 'type' => 'int', 'unsigned' => true, 'nullable' => false, 'default' => '0'],
        ]]);

        $this->assertSame('ui_add_notes_and_1_more_to_t', $b['slug']);
        $this->assertCount(3, $b['sql']); // two columns + one index
        $this->assertStringContainsString("hasColumn('t', 'notes')", $b['php']);
        $this->assertStringContainsString("hasColumn('t', 'score')", $b['php']);
        $this->assertStringContainsString("\$table->index(['notes'], 'idx_t_notes');", $b['php']);
        $this->assertStringContainsString("\$table->dropColumn('score');", $b['php']);
        // down() undoes the last column first
        $this->assertLessThan(strpos($b['php'], "dropColumn('notes')"), strpos($b['php'], "dropColumn('score')"));

        $tmp = tempnam(sys_get_temp_dir(), 'mig').'.php';
        file_put_contents($tmp, $b['php']);
        exec('php -l '.escapeshellarg($tmp), $out, $code);
        @unlink($tmp);
        $this->assertSame(0, $code, implode("\n", $out));
    }

    public function test_add_several_columns_reports_the_bad_row(): void
    {
        $rows = [
            ['column' => 'ok_col', 'type' => 'int', 'nullable' => true],
            ['column' => 'ok_col', 'type' => 'int', 'nullable' => true], // same name twice
        ];
        try {
            $this->build(['operation' => 'add_column', 'columns' => $rows]);
            $this->fail('expected a duplicate error');
        } catch (SchemaChangeException $e) {
            $this->assertSame('columns', $e->field);
            $this->assertStringStartsWith('Column 2:', $e->getMessage());
        }

        $this->rejects('columns', ['operation' => 'add_column', 'columns' => [['column' => 'name', 'type' => 'int', 'nullable' => true]]]); // exists already
        $this->rejects('columns', ['operation' => 'add_column', 'columns' => [['column' => 'qty2', 'type' => 'int', 'nullable' => false]]]); // existing rows need null/default
        $this->rejects('columns', ['operation' => 'add_column', 'columns' => array_fill(0, 21, ['column' => 'abc', 'type' => 'int', 'nullable' => true])]);
    }
}
