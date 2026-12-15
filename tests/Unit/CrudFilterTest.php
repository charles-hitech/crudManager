<?php

namespace Tests\Unit;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Processors\MySqlProcessor;
use Modules\Settings\Services\CrudFilter as F;
use PHPUnit\Framework\TestCase;

class CrudFilterTest extends TestCase
{
    private function cols(): array
    {
        $c = fn (string $name, string $type, array $extra = []) => $extra + ['name' => $name, 'field_type' => $type, 'options' => []];

        return [
            $c('status', 'select', ['options' => [['value' => 'pending', 'label' => 'P'], ['value' => 'synced', 'label' => 'S']]]),
            $c('active', 'switch'),
            $c('qty', 'number', ['filterable' => true]),
            $c('added', 'date', ['filterable' => true]),
            $c('created_at', 'datetime'),
            $c('name', 'text'),                                   // not filterable by default
            $c('code', 'text', ['filterable' => true]),
            $c('password', 'text', ['filterable' => true]),       // secret: never filterable
            $c('notes', 'text', ['filterable' => false]),
        ];
    }

    private function filter(array $input): array
    {
        $conn = new Connection(fn () => null);
        $q = (new Builder($conn, new MySqlGrammar($conn), new MySqlProcessor))->from('t');
        $n = F::apply($q, 't', $this->cols(), $input);

        return [$n, $q->toSql(), $q->getBindings()];
    }

    public function test_select_must_be_one_of_the_options(): void
    {
        [$n, $sql, $b] = $this->filter(['status' => 'synced']);
        $this->assertSame(1, $n);
        $this->assertStringContainsString('`t`.`status` = ?', $sql);
        $this->assertSame(['synced'], $b);

        [$n] = $this->filter(['status' => "x' OR 1=1 --"]);
        $this->assertSame(0, $n);
    }

    public function test_switch_values(): void
    {
        $this->assertSame([1], $this->filter(['active' => '1'])[2]);
        $this->assertSame([0], $this->filter(['active' => '0'])[2]);
        $this->assertSame(0, $this->filter(['active' => ''])[0]);
        $this->assertSame(0, $this->filter(['active' => 'maybe'])[0]);
    }

    public function test_number_and_date_ranges(): void
    {
        [$n, $sql, $b] = $this->filter(['qty' => ['from' => '5', 'to' => '9.5']]);
        $this->assertSame(2, $n);
        $this->assertStringContainsString('`t`.`qty` >= ?', $sql);
        $this->assertSame(['5', '9.5'], $b);

        $this->assertSame(0, $this->filter(['qty' => ['from' => 'abc']])[0]);

        [, , $b] = $this->filter(['added' => ['from' => '2026-12-01', 'to' => '2026-12-31']]);
        $this->assertSame(['2026-12-01', '2026-12-31'], $b);

        [, , $b] = $this->filter(['created_at' => ['from' => '2026-12-01', 'to' => '2026-12-31']]);
        $this->assertSame(['2026-12-01 00:00:00', '2026-12-31 23:59:59'], $b); // `to` covers the whole day
    }

    public function test_bad_dates_are_dropped(): void
    {
        foreach (['2026-13-01', '2026-02-30', '01/12/2026', 'yesterday', ''] as $bad) {
            $this->assertSame(0, $this->filter(['added' => ['from' => $bad]])[0], $bad);
        }
    }

    public function test_text_contains_escapes_wildcards(): void
    {
        [$n, $sql, $b] = $this->filter(['code' => '50%_off']);
        $this->assertSame(1, $n);
        $this->assertStringContainsString('`t`.`code` like ?', $sql);
        $this->assertSame(['%50\%\_off%'], $b);
    }

    public function test_only_filterable_known_columns_are_used(): void
    {
        [$n, $sql] = $this->filter(['name' => 'x', 'notes' => 'x', 'password' => 'x', 'nope' => 'x', 'id`; drop' => 'x']);
        $this->assertSame(0, $n);
        $this->assertStringNotContainsString('where', $sql);
    }

    public function test_arrays_where_scalars_are_expected_do_not_break(): void
    {
        $this->assertSame(0, $this->filter(['status' => ['a'], 'code' => ['a'], 'active' => ['1']])[0]);
        $this->assertSame(0, $this->filter(['qty' => 'x', 'added' => 'x'])[0]);
    }

    public function test_default_filterable_follows_the_type(): void
    {
        $this->assertTrue(F::isFilterable(['name' => 'a', 'field_type' => 'select']));
        $this->assertFalse(F::isFilterable(['name' => 'a', 'field_type' => 'date']));       // audit-style dates are opt-in
        $this->assertFalse(F::isFilterable(['name' => 'updated_at', 'field_type' => 'datetime']));
        $this->assertTrue(F::isFilterable(['name' => 'created_at', 'field_type' => 'datetime']));
        $this->assertTrue(F::isFilterable(['name' => 'updated_at', 'field_type' => 'datetime', 'filterable' => true]));
        $this->assertFalse(F::isFilterable(['name' => 'a', 'field_type' => 'text']));
        $this->assertFalse(F::isFilterable(['name' => 'master_password', 'field_type' => 'select']));
    }
}
