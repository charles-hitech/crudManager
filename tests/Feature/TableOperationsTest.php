<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Settings\Services\SchemaChangeException;
use Modules\Settings\Services\TableOperations;
use Tests\TestCase;

class TableOperationsTest extends TestCase
{
    private function scratch(): string
    {
        $t = 'zz_ops_test_'.substr(md5(uniqid('', true)), 0, 6);
        DB::statement("CREATE TABLE `$t` (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20)) ENGINE=InnoDB");
        DB::statement("INSERT INTO `$t` (name) VALUES ('a'), ('b'), ('c')");

        return $t;
    }

    private function drop(string ...$tables): void
    {
        foreach ($tables as $t) {
            DB::statement("DROP TABLE IF EXISTS `$t`");
        }
    }

    private function exists(string $t): bool
    {
        return DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('TABLE_NAME', $t)->exists();
    }

    public function test_rename_moves_the_table(): void
    {
        $a = $this->scratch();
        $b = $a.'_x';
        try {
            TableOperations::rename($a, $b);
            $this->assertFalse($this->exists($a));
            $this->assertTrue($this->exists($b));
        } finally {
            $this->drop($a, $b);
        }
    }

    public function test_options_are_applied(): void
    {
        $t = $this->scratch();
        try {
            TableOperations::options($t, ['comment' => "it's a test", 'auto_increment' => 500, 'row_format' => 'DYNAMIC']);
            $i = TableOperations::info($t);
            $this->assertSame("it's a test", $i['comment']);
            $this->assertSame('DYNAMIC', $i['row_format']);
            $this->assertGreaterThanOrEqual(500, $i['auto_increment']);
        } finally {
            $this->drop($t);
        }
    }

    public function test_copy_modes(): void
    {
        $a = $this->scratch();
        $s = $a.'_s';
        $d = $a.'_d';
        try {
            $r = TableOperations::copy($a, $s, 'structure');
            $this->assertSame(0, DB::table($s)->count());
            $this->assertSame($s, $r['target']);

            TableOperations::copy($a, $s, 'data');
            $this->assertSame(3, DB::table($s)->count());

            TableOperations::copy($a, $d, 'structure_data');
            $this->assertSame(3, DB::table($d)->count());

            try {
                TableOperations::copy($a, $d, 'structure_data');
                $this->fail('existing target must need DROP TABLE');
            } catch (SchemaChangeException) {
            }
            TableOperations::copy($a, $d, 'structure', true);
            $this->assertSame(0, DB::table($d)->count());
        } finally {
            $this->drop($a, $s, $d);
        }
    }

    public function test_truncate_delete_and_drop(): void
    {
        $t = $this->scratch();
        try {
            $this->assertSame(3, TableOperations::deleteAll($t)['deleted']);
            DB::statement("INSERT INTO `$t` (name) VALUES ('z')");
            TableOperations::truncate($t);
            $this->assertSame(0, DB::table($t)->count());
            TableOperations::drop($t);
            $this->assertFalse($this->exists($t));
        } finally {
            $this->drop($t);
        }
    }

    public function test_structure_change_and_drop_column(): void
    {
        $t = $this->scratch();
        try {
            $s = TableOperations::structure($t);
            $this->assertSame(['id', 'name'], array_column($s['columns'], 'name'));
            $this->assertTrue($s['columns'][0]['primary']);

            $r = TableOperations::changeColumn($t, 'name', ['name' => 'title', 'type' => 'varchar(50)', 'nullable' => true, 'default_kind' => 'value', 'default' => "o'k", 'comment' => 'the title']);
            $this->assertSame('title', $r['column']);
            $c = TableOperations::structure($t)['columns'][1];
            $this->assertSame('title', $c['name']);
            $this->assertSame('varchar(50)', $c['type']);
            $this->assertSame("o'k", $c['default']);
            $this->assertSame('the title', $c['comment']);
            $this->assertSame(3, DB::table($t)->count());

            TableOperations::dropColumn($t, 'title');
            $this->assertSame(['id'], array_column(TableOperations::structure($t)['columns'], 'name'));
        } finally {
            $this->drop($t);
        }
    }

    public function test_column_refusals(): void
    {
        $t = $this->scratch();
        try {
            $calls = [
                fn () => TableOperations::changeColumn('users', 'id', ['type' => 'bigint']),
                fn () => TableOperations::dropColumn('users', 'id'),
                fn () => TableOperations::dropColumn($t, 'id'),                                            // primary key
                fn () => TableOperations::dropColumn($t, 'nope'),
                fn () => TableOperations::changeColumn($t, 'name', ['name' => 'id', 'type' => 'int']),     // duplicate
                fn () => TableOperations::changeColumn($t, 'name', ['type' => 'varchar(20); drop table x']),
                fn () => TableOperations::changeColumn($t, 'name', ['type' => 'evil']),
                fn () => TableOperations::changeColumn($t, 'name', ['type' => 'varchar(20)', 'collation' => 'nope']),
                fn () => TableOperations::changeColumn($t, 'name', ['type' => 'varchar(20)', 'default_kind' => 'null', 'nullable' => false]),
                fn () => TableOperations::changeColumn($t, 'name', ['type' => 'text', 'default_kind' => 'value', 'default' => 'x', 'nullable' => true]),
                fn () => TableOperations::changeColumn($t, 'id', ['type' => 'int', 'nullable' => true]),   // auto_increment must stay NOT NULL
            ];
            foreach ($calls as $i => $c) {
                try {
                    $c();
                    $this->fail("call #$i must be refused");
                } catch (SchemaChangeException $e) {
                    $this->assertNotSame('', $e->getMessage());
                }
            }
            $this->drop($t);
            $one = 'zz_ops_one_'.substr(md5(uniqid('', true)), 0, 6);
            DB::statement("CREATE TABLE `$one` (a INT)");
            try {
                TableOperations::dropColumn($one, 'a');
                $this->fail('last column must be refused');
            } catch (SchemaChangeException) {
            } finally {
                $this->drop($one);
            }
        } finally {
            $this->drop($t);
        }
    }

    public function test_protected_bad_and_missing_tables_are_refused(): void
    {
        $t = $this->scratch();
        try {
            $calls = [
                fn () => TableOperations::drop('users'),
                fn () => TableOperations::truncate('settings'),
                fn () => TableOperations::deleteAll('migrations'),
                fn () => TableOperations::rename('users', 'zz_users2'),
                fn () => TableOperations::options('users', ['comment' => 'x']),
                fn () => TableOperations::copy('users', 'zz_users_copy', 'structure_data'),
                fn () => TableOperations::copy($t, 'users', 'structure', true),
                fn () => TableOperations::rename($t, 'bad name!'),
                fn () => TableOperations::rename($t, $t),
                fn () => TableOperations::drop('zz_does_not_exist'),
                fn () => TableOperations::copy($t, $t.'_c', 'nonsense'),
                fn () => TableOperations::options($t, ['engine' => 'Nope']),
            ];
            foreach ($calls as $i => $c) {
                try {
                    $c();
                    $this->fail("call #$i must be refused");
                } catch (SchemaChangeException $e) {
                    $this->assertNotSame('', $e->getMessage());
                }
            }
            $this->assertTrue($this->exists('users'));
        } finally {
            $this->drop($t);
        }
    }
}
