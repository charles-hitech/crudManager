<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Settings\Services\RowDeleter;
use Modules\Settings\Services\RowEditor;
use Modules\Settings\Services\SchemaChangeException;
use Modules\Settings\Services\SqlQueryGuard;
use Modules\Settings\Services\SqlQueryRunner;
use Modules\Settings\Services\TableExporter;
use Tests\TestCase;

class SqlQueryToolTest extends TestCase
{
    private function refused(string $sql): string
    {
        try {
            SqlQueryGuard::check($sql, 'crud_manager');
        } catch (SchemaChangeException $e) {
            return $e->getMessage();
        }
        $this->fail("Should have been refused: $sql");
    }

    public function test_table_list_carries_column_names_but_not_for_protected_tables(): void
    {
        $by = collect(TableExporter::tables())->keyBy('name');
        $this->assertContains('id', $by['activity_log']['columns']);
        foreach ($by as $t) {
            if ($t['protected']) {
                $this->assertSame([], $t['columns'], $t['name']);
            }
        }
    }

    public function test_plain_selects_are_accepted(): void
    {
        foreach ([
            'SELECT * FROM activity_log',
            "select id, level from activity_log where level = 'info' order by id desc limit 5;",
            'SELECT a.id, b.level FROM activity_log a JOIN activity_log b ON a.id = b.id',
            "SELECT REPLACE(message, 'a', 'b') AS m, updated_at, created_at FROM activity_log -- trailing comment",
            "SELECT 'DROP TABLE users; INTO OUTFILE' AS words",
        ] as $sql) {
            $this->assertNotEmpty(SqlQueryGuard::check($sql, 'crud_manager')['sql'], $sql);
        }
    }

    public function test_anything_that_writes_reads_files_or_chains_statements_is_refused(): void
    {
        foreach ([
            'DROP TABLE activity_log', 'UPDATE activity_log SET level = 1', 'DELETE FROM activity_log', 'SELECT 1; DROP TABLE x', 'SELECT 1; SELECT 2',
            "SELECT * FROM activity_log INTO OUTFILE '/tmp/x'", 'SELECT LOAD_FILE(\'/etc/passwd\')', 'SELECT SLEEP(10)', 'SELECT BENCHMARK(1000000, MD5(1))',
            'SELECT * FROM activity_log FOR UPDATE', 'SELECT @@version', 'SHOW TABLES', 'WITH x AS (SELECT 1) SELECT * FROM x', '', '/* only a comment */',
        ] as $sql) {
            $this->assertNotSame('', $this->refused($sql), $sql);
        }
    }

    public function test_comments_never_reach_the_database_so_hidden_commands_in_them_do_not_run(): void
    {
        $r = SqlQueryGuard::check('SELECT * FROM activity_log /*!50000 ; DROP TABLE x */ -- ; DELETE FROM y', 'crud_manager');
        $this->assertSame('SELECT * FROM activity_log', $r['sql']);
    }

    public function test_protected_tables_and_system_schemas_are_refused_however_they_are_written(): void
    {
        foreach ([
            'SELECT * FROM users', 'SELECT * FROM `users`', 'SELECT * FROM crud_manager.users', 'select * from USERS',
            'SELECT * FROM activity_log WHERE id IN (SELECT id FROM users)', 'SELECT * FROM settings', 'SELECT * FROM app_settings',
            'SELECT * FROM information_schema.TABLES', 'SELECT * FROM mysql.user', 'SELECT * FROM other_db.activity_log', 'SELECT * FROM personal_access_tokens',
        ] as $sql) {
            $this->assertNotSame('', $this->refused($sql), $sql);
        }
    }

    public function test_only_plain_single_table_results_can_be_deleted_from(): void
    {
        $ok = fn ($sql) => SqlQueryGuard::check($sql, 'crud_manager');
        $this->assertSame('activity_log', $ok('SELECT * FROM activity_log')['table']);
        $this->assertSame('activity_log', $ok("SELECT id, message FROM `activity_log` a WHERE a.level = 'error' ORDER BY id DESC LIMIT 20")['table']);
        foreach ([
            'SELECT a.id FROM activity_log a JOIN activity_log b ON a.id = b.id', 'SELECT level, COUNT(*) FROM activity_log GROUP BY level', 'SELECT DISTINCT level FROM activity_log',
            'SELECT id FROM activity_log UNION SELECT id FROM activity_log', 'SELECT * FROM (SELECT * FROM activity_log) x', 'SELECT * FROM activity_log, activity_log b',
        ] as $sql) {
            $r = $ok($sql);
            $this->assertNull($r['table'], $sql);
            $this->assertNotEmpty($r['why']);
        }
    }

    public function test_the_runner_returns_rows_columns_and_hides_ciphertext(): void
    {
        $r = SqlQueryRunner::run("SELECT 1 AS one, 'enc:v1:abcdef' AS secret, 'plain' AS txt");
        $this->assertSame(['one', 'secret', 'txt'], $r['columns']);
        $this->assertSame(SqlQueryRunner::HIDDEN, $r['rows'][0]['secret']);
        $this->assertSame('plain', $r['rows'][0]['txt']);
        $this->assertFalse($r['deletable']);
        $this->assertFalse($r['more']);
    }

    public function test_more_than_500_rows_are_cut_and_flagged(): void
    {
        $r = SqlQueryRunner::run('SELECT a.n + b.n * 100 AS n FROM (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9 UNION SELECT 10 UNION SELECT 11 UNION SELECT 12 UNION SELECT 13 UNION SELECT 14 UNION SELECT 15 UNION SELECT 16 UNION SELECT 17 UNION SELECT 18 UNION SELECT 19 UNION SELECT 20 UNION SELECT 21 UNION SELECT 22 UNION SELECT 23 UNION SELECT 24 UNION SELECT 25 UNION SELECT 26 UNION SELECT 27 UNION SELECT 28 UNION SELECT 29 UNION SELECT 30 UNION SELECT 31 UNION SELECT 32 UNION SELECT 33 UNION SELECT 34 UNION SELECT 35 UNION SELECT 36 UNION SELECT 37 UNION SELECT 38 UNION SELECT 39 UNION SELECT 40 UNION SELECT 41 UNION SELECT 42 UNION SELECT 43 UNION SELECT 44 UNION SELECT 45 UNION SELECT 46 UNION SELECT 47 UNION SELECT 48 UNION SELECT 49 UNION SELECT 50 UNION SELECT 51 UNION SELECT 52 UNION SELECT 53 UNION SELECT 54 UNION SELECT 55 UNION SELECT 56 UNION SELECT 57 UNION SELECT 58 UNION SELECT 59 UNION SELECT 60 UNION SELECT 61 UNION SELECT 62 UNION SELECT 63 UNION SELECT 64 UNION SELECT 65 UNION SELECT 66 UNION SELECT 67 UNION SELECT 68 UNION SELECT 69 UNION SELECT 70 UNION SELECT 71 UNION SELECT 72 UNION SELECT 73 UNION SELECT 74 UNION SELECT 75 UNION SELECT 76 UNION SELECT 77 UNION SELECT 78 UNION SELECT 79 UNION SELECT 80 UNION SELECT 81 UNION SELECT 82 UNION SELECT 83 UNION SELECT 84 UNION SELECT 85 UNION SELECT 86 UNION SELECT 87 UNION SELECT 88 UNION SELECT 89 UNION SELECT 90 UNION SELECT 91 UNION SELECT 92 UNION SELECT 93 UNION SELECT 94 UNION SELECT 95 UNION SELECT 96 UNION SELECT 97 UNION SELECT 98 UNION SELECT 99) a CROSS JOIN (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6) b');
        $this->assertCount(SqlQueryRunner::MAX_ROWS, $r['rows']);
        $this->assertTrue($r['more']);
    }

    public function test_page_returns_the_total_a_slice_and_clamps_sizes(): void
    {
        $sql = 'SELECT a.n + b.n * 10 AS n FROM (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a CROSS JOIN (SELECT 0 n UNION SELECT 1 UNION SELECT 2) b ORDER BY n';
        $p1 = SqlQueryRunner::page($sql);
        $this->assertSame([30, 3, 10, 10, 1], [$p1['total'], $p1['pages'], $p1['per_page'], count($p1['rows']), $p1['page']]);
        $this->assertSame(0, $p1['rows'][0]['n']);
        $p3 = SqlQueryRunner::page($sql, 3);
        $this->assertSame(20, $p3['rows'][0]['n']);
        $this->assertSame(20, SqlQueryRunner::page($sql, 1, 20)['per_page']);
        $this->assertSame(10, SqlQueryRunner::page($sql, 1, 77)['per_page'], 'a size that is not offered falls back to 10');
        $this->assertSame(3, SqlQueryRunner::page($sql, 99)['page'], 'a too-high page is clamped');
        $this->assertSame(30, SqlQueryRunner::page($sql, 1, 500)['total']);
    }

    public function test_page_hides_ciphertext_and_reports_deletable(): void
    {
        $r = SqlQueryRunner::page("SELECT 1 AS one, 'enc:v1:abcdef' AS secret");
        $this->assertSame(SqlQueryRunner::HIDDEN, $r['rows'][0]['secret']);
        $this->assertFalse($r['deletable']);
        $this->assertSame(1, $r['total']);
    }

    public function test_a_database_error_comes_back_as_a_readable_message(): void
    {
        try {
            SqlQueryRunner::run('SELECT * FROM zz_no_such_table_9');
            $this->fail('expected an error');
        } catch (SchemaChangeException $e) {
            $this->assertStringContainsString("doesn't exist", $e->getMessage());
            $this->assertStringNotContainsString('SQLSTATE', $e->getMessage());
        }
        try {
            SqlQueryRunner::run('SELECT 1 AS a, 2 AS a');
            $this->fail('expected an error');
        } catch (SchemaChangeException $e) {
            $this->assertStringContainsString('alias', $e->getMessage());
        }
    }

    public function test_rows_picked_from_a_table_can_be_deleted_and_nothing_else(): void
    {
        $t = 'zz_tool_test_'.substr(md5((string) microtime(true)), 0, 6);
        DB::statement("CREATE TABLE `$t` (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20), api_token VARCHAR(30))");
        try {
            DB::table($t)->insert([['name' => 'a', 'api_token' => 'enc:v1:xx'], ['name' => 'b', 'api_token' => 'x'], ['name' => 'c', 'api_token' => 'y']]);

            $r = SqlQueryRunner::run("SELECT * FROM `$t` ORDER BY id");
            $this->assertTrue($r['deletable']);
            $this->assertSame([$t, 'id'], [$r['table'], $r['pk']]);
            $this->assertSame(SqlQueryRunner::HIDDEN, $r['rows'][0]['api_token']);

            $no = SqlQueryRunner::run("SELECT name FROM `$t`");
            $this->assertFalse($no['deletable'], 'the primary key must be in the result');
            $this->assertStringContainsString('primary key', $no['why']);

            $ids = DB::table($t)->whereIn('name', ['a', 'b'])->pluck('id')->all();
            $del = RowDeleter::delete($t, $ids);
            $this->assertSame(2, $del['deleted']);
            $this->assertSame(SqlQueryRunner::HIDDEN, $del['snapshot'][0]['api_token']);
            $this->assertSame(['c'], DB::table($t)->pluck('name')->all());

            $this->expectException(SchemaChangeException::class);
            RowDeleter::delete($t, $ids); // already gone
        } finally {
            DB::statement("DROP TABLE IF EXISTS `$t`");
        }
    }

    public function test_a_row_can_be_edited_but_not_its_key_or_protected_columns(): void
    {
        $t = 'zz_tool_test_'.substr(md5((string) microtime(true)), 0, 6);
        DB::statement("CREATE TABLE `$t` (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20) NOT NULL, note TEXT NULL, qty INT NULL, kind ENUM('a','b') NOT NULL DEFAULT 'a', api_token VARCHAR(30))");
        try {
            $id = DB::table($t)->insertGetId(['name' => 'one', 'note' => 'n', 'qty' => 3, 'api_token' => 'enc:v1:xx']);

            $info = RowEditor::load($t, $id);
            $by = collect($info['columns'])->keyBy('name');
            $this->assertTrue($by['id']['readonly']);
            $this->assertTrue($by['api_token']['readonly']);
            $this->assertNull($info['row']['api_token'], 'ciphertext is never sent to the page');
            $this->assertFalse($by['name']['readonly']);
            $this->assertSame('select', $by['kind']['input']);

            $r = RowEditor::update($t, $id, ['name' => 'two', 'qty' => '', 'note' => 'n']);
            $this->assertSame(['name', 'qty'], array_keys($r['changes']));
            $row = DB::table($t)->where('id', $id)->first();
            $this->assertSame('two', $row->name);
            $this->assertNull($row->qty);
            $this->assertSame('enc:v1:xx', $row->api_token);

            foreach ([['id' => 9], ['api_token' => 'x'], ['nope' => 1], ['name' => null], ['kind' => 'z'], ['qty' => 'abc'], ['name' => 'two']] as $bad) {
                try {
                    RowEditor::update($t, $id, $bad);
                    $this->fail('must be refused: '.json_encode($bad));
                } catch (SchemaChangeException $e) {
                    $this->assertNotSame('', $e->getMessage());
                }
            }
        } finally {
            DB::statement("DROP TABLE IF EXISTS `$t`");
        }
    }

    public function test_a_query_result_exports_as_csv_and_sql_without_secrets(): void
    {
        $t = 'zz_tool_test_'.substr(md5((string) microtime(true)), 0, 6);
        DB::statement("CREATE TABLE `$t` (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40), api_token VARCHAR(30), note VARCHAR(30))");
        try {
            DB::table($t)->insert([['name' => 'a,"b"', 'api_token' => 'secret', 'note' => 'enc:v1:xx'], ['name' => "it's", 'api_token' => 'x', 'note' => '=1+1']]);
            $csv = '';
            $r = SqlQueryRunner::export("SELECT * FROM `$t` ORDER BY id", 'csv', function ($c) use (&$csv) {
                $csv .= $c;
            });
            $this->assertSame(2, $r['rows']);
            $this->assertStringStartsWith("\xEF\xBB\xBFid,name,api_token,note", $csv);
            $this->assertStringContainsString('"a,""b"""', $csv);
            $this->assertStringNotContainsString('secret', $csv);
            $this->assertStringNotContainsString('enc:v1', $csv);

            $sql = '';
            SqlQueryRunner::export("SELECT id, name FROM `$t` ORDER BY id", 'sql', function ($c) use (&$sql) {
                $sql .= $c;
            });
            $this->assertStringContainsString("INSERT INTO `$t` (`id`, `name`) VALUES", $sql);
            $this->assertStringContainsString("'it\'s'", $sql);

            $this->expectException(SchemaChangeException::class);
            SqlQueryRunner::export('SELECT * FROM users', 'csv', function () {});
        } finally {
            DB::statement("DROP TABLE IF EXISTS `$t`");
        }
    }

    public function test_export_refuses_anything_but_a_select(): void
    {
        $this->expectException(SchemaChangeException::class);
        SqlQueryRunner::export('DELETE FROM activity_log', 'csv', function () {});
    }

    public function test_protected_tables_cannot_be_edited(): void
    {
        foreach (['users', 'settings', 'zz_does_not_exist'] as $t) {
            try {
                RowEditor::load($t, 1);
                $this->fail("$t must be refused");
            } catch (SchemaChangeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->addToAssertionCount(1);
    }

    public function test_deleting_from_protected_tables_or_with_bad_ids_is_refused(): void
    {
        foreach (['users', 'settings', 'migrations', 'zz_does_not_exist'] as $t) {
            try {
                RowDeleter::delete($t, [1]);
                $this->fail("$t must be refused");
            } catch (SchemaChangeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->expectException(SchemaChangeException::class);
        RowDeleter::delete('activity_log', []);
    }

    public function test_export_cells_hide_ciphertext_defuse_formulas_and_escape_sql(): void
    {
        $this->assertSame('[encrypted]', TableExporter::csvValue('enc:v1:abc'));
        $this->assertSame("'=SUM(A1)", TableExporter::csvValue('=SUM(A1)'));
        $this->assertSame('-5', TableExporter::csvValue(-5));
        $this->assertSame('', TableExporter::csvValue(null));
        $this->assertSame("a,\"b \"\"q\"\"\"\r\n", TableExporter::csvLine(['a', 'b "q"']));
        $pdo = DB::connection()->getPdo();
        $this->assertSame('NULL', TableExporter::sqlValue($pdo, null));
        $this->assertSame('5', TableExporter::sqlValue($pdo, 5));
        $this->assertSame("'it\\'s'", TableExporter::sqlValue($pdo, "it's"));
        $this->assertSame('0x'.bin2hex("\xff\xfe"), TableExporter::sqlValue($pdo, "\xff\xfe"));
    }

    public function test_exporting_a_table_streams_structure_csv_and_sql_and_never_the_secret_columns(): void
    {
        $t = 'zz_tool_exp_'.substr(md5((string) microtime(true)), 0, 6);
        DB::statement("CREATE TABLE `$t` (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20), api_token VARCHAR(30))");
        try {
            DB::table($t)->insert([['name' => 'a,b', 'api_token' => 'SECRETVALUE'], ['name' => 'c', 'api_token' => 'enc:v1:zz']]);
            foreach (['structure', 'csv', 'sql'] as $kind) {
                TableExporter::assertExportable($t, $kind);
                $buf = '';
                $res = TableExporter::stream($t, $kind, function ($c) use (&$buf) {
                    $buf .= $c;
                });
                $this->assertStringNotContainsString('SECRETVALUE', $buf, $kind);
                $kind === 'structure' ? $this->assertStringContainsString("CREATE TABLE `$t`", $buf) : $this->assertSame(2, $res['rows']);
                if ($kind === 'csv') {
                    $this->assertStringContainsString("1,\"a,b\",\r\n", $buf);
                }
                if ($kind === 'sql') {
                    $this->assertStringContainsString('INSERT INTO `'.$t.'`', $buf);
                    $this->assertSame(['api_token'], $res['masked']);
                }
            }
        } finally {
            DB::statement("DROP TABLE IF EXISTS `$t`");
        }
        $this->expectException(SchemaChangeException::class);
        TableExporter::assertExportable('users', 'csv');
    }
}
