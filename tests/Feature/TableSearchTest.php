<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Settings\Services\SchemaChangeException;
use Modules\Settings\Services\SqlQueryGuard;
use Modules\Settings\Services\TableSearcher;
use Tests\TestCase;

class TableSearchTest extends TestCase
{
    private string $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = 'zz_search_test_'.substr(md5((string) microtime(true)), 0, 6);
        DB::statement("CREATE TABLE `{$this->t}` (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40), level ENUM('info','error') NOT NULL DEFAULT 'info', qty INT NULL, active TINYINT(1) NOT NULL DEFAULT 1, made DATE NULL, api_token VARCHAR(40) NULL)");
        DB::table($this->t)->insert([
            ['name' => 'alpha', 'level' => 'info', 'qty' => 1, 'made' => '2026-01-05', 'api_token' => 'secret-1'],
            ['name' => 'beta_50%', 'level' => 'error', 'qty' => 5, 'made' => '2026-02-10', 'api_token' => 'secret-2'],
            ['name' => 'betax', 'level' => 'error', 'qty' => null, 'made' => null, 'api_token' => 'secret-3'],
            ['name' => 'gamma', 'level' => 'info', 'qty' => 9, 'made' => '2026-03-15', 'api_token' => null],
        ]);
    }

    protected function tearDown(): void
    {
        DB::statement("DROP TABLE IF EXISTS `{$this->t}`");
        parent::tearDown();
    }

    private function names(array $filters, array $extra = []): array
    {
        $r = TableSearcher::run($this->t, $filters, ...$extra);

        return array_column($r['rows'], 'name');
    }

    private function refused(callable $fn): string
    {
        try {
            $fn();
        } catch (SchemaChangeException $e) {
            $this->assertNotSame('', $e->getMessage());

            return $e->getMessage();
        }
        $this->fail('Should have been refused');
    }

    public function test_columns_have_kinds_enum_options_and_secret_columns_are_not_searchable(): void
    {
        $by = collect(TableSearcher::columns($this->t))->keyBy('name');
        $this->assertSame('number', $by['id']['kind']);
        $this->assertSame('enum', $by['level']['kind']);
        $this->assertSame(['info', 'error'], array_column($by['level']['options'], 'value'));
        $this->assertSame('bool', $by['active']['kind']);
        $this->assertSame('date', $by['made']['kind']);
        $this->assertFalse($by['api_token']['searchable']);
        $this->assertTrue($by['name']['searchable']);
    }

    public function test_protected_and_unknown_tables_are_refused(): void
    {
        $this->refused(fn () => TableSearcher::columns('zz_no_such_table_9'));
        $this->refused(fn () => TableSearcher::columns('users; DROP TABLE users'));
        $this->refused(fn () => TableSearcher::columns('migrations'));
    }

    public function test_operators(): void
    {
        $f = fn ($c, $op, $v = '', $v2 = '') => [['column' => $c, 'op' => $op, 'value' => $v, 'value2' => $v2]];
        $this->assertSame(['alpha'], $this->names($f('name', '=', 'alpha')));
        $this->assertEqualsCanonicalizing(['beta_50%', 'betax'], $this->names($f('name', 'LIKE', 'beta%')));
        $this->assertSame(['beta_50%'], $this->names($f('name', 'LIKE %...%', '50%')), 'percent is literal');
        $this->assertSame(['beta_50%'], $this->names($f('name', 'LIKE %...%', 'a_5')), 'underscore is literal');
        $this->assertEqualsCanonicalizing(['alpha', 'gamma'], $this->names($f('level', '=', 'info')));
        $this->assertEqualsCanonicalizing(['alpha', 'gamma'], $this->names($f('name', 'IN', 'alpha, gamma , nope')));
        $this->assertSame(['beta_50%'], $this->names($f('qty', 'BETWEEN', '2', '8')));
        $this->assertSame(['betax'], $this->names($f('qty', 'IS NULL')));
        $this->assertCount(3, $this->names($f('qty', 'IS NOT NULL')));
        $this->assertSame(['gamma'], $this->names($f('qty', '>', '5')));
        $this->assertSame(['alpha'], $this->names($f('made', '<', '2026-02-01')));
        $this->assertCount(4, $this->names($f('name', '=', '')), 'an empty value is ignored');
    }

    public function test_filters_combine_with_and(): void
    {
        $this->assertSame(['betax'], $this->names([
            ['column' => 'level', 'op' => '=', 'value' => 'error'],
            ['column' => 'name', 'op' => 'NOT LIKE', 'value' => 'beta\\_%'],
        ]));
    }

    public function test_bad_input_is_rejected(): void
    {
        $this->refused(fn () => TableSearcher::run($this->t, [['column' => 'nope', 'op' => '=', 'value' => '1']]));
        $this->refused(fn () => TableSearcher::run($this->t, [['column' => 'name', 'op' => '; DROP TABLE x', 'value' => '1']]));
        $this->refused(fn () => TableSearcher::run($this->t, [['column' => 'qty', 'op' => 'BETWEEN', 'value' => '1', 'value2' => '']]));
        $this->refused(fn () => TableSearcher::run($this->t, array_fill(0, TableSearcher::MAX_FILTERS + 1, ['column' => 'name', 'op' => '=', 'value' => 'a'])));
    }

    public function test_secret_columns_cannot_be_filtered_and_never_appear(): void
    {
        $this->refused(fn () => TableSearcher::run($this->t, [['column' => 'api_token', 'op' => '=', 'value' => 'secret-1']]));
        $r = TableSearcher::run($this->t, []);
        $this->assertNotContains('api_token', $r['columns']);
        $this->assertArrayNotHasKey('api_token', $r['rows'][0]);
        $this->assertStringNotContainsString('secret-1', json_encode($r));
    }

    public function test_pagination_sorting_and_page_size_cap(): void
    {
        DB::table($this->t)->insert(array_map(fn ($i) => ['name' => 'row'.$i], range(1, 21))); // 25 rows
        $r = TableSearcher::run($this->t, []);
        $this->assertSame([25, 3, 10, 10], [$r['total'], $r['pages'], $r['per_page'], count($r['rows'])], 'default page size is 10');
        $this->assertCount(5, TableSearcher::run($this->t, [], 3)['rows']);
        $this->assertSame(20, TableSearcher::run($this->t, [], 1, 20)['per_page']);
        $this->assertSame(500, TableSearcher::run($this->t, [], 1, 500)['per_page']);
        $this->assertSame(10, TableSearcher::run($this->t, [], 1, 33)['per_page'], 'a size that is not offered falls back to 10');
        $this->assertSame(['row9', 'row8', 'row7'], array_slice(array_column(TableSearcher::run($this->t, [], 1, 10, 'name', 'desc')['rows'], 'name'), 0, 3));
        $this->assertSame(3, TableSearcher::run($this->t, [], 99)['page'], 'a too-high page is clamped');
        $sql = TableSearcher::run($this->t, [['column' => 'level', 'op' => '=', 'value' => 'error']])['sql'];
        $this->assertStringContainsString("`level` = 'error'", $sql);
        $this->assertStringStartsWith('select * from', $sql);
    }

    public function test_result_carries_row_action_fields_and_a_valid_export_query(): void
    {
        $r = TableSearcher::run($this->t, [['column' => 'level', 'op' => '=', 'value' => 'error']]);
        $this->assertTrue($r['deletable']);
        $this->assertSame([$this->t, 'id'], [$r['table'], $r['pk']]);
        $this->assertStringNotContainsStringIgnoringCase('limit', $r['export_sql']);
        $g = SqlQueryGuard::check($r['export_sql'], DB::connection()->getDatabaseName());
        $this->assertSame($this->t, $g['table']);
        $this->assertCount(2, DB::select($r['export_sql']), 'the export query returns the same rows as the filter');
    }
}
