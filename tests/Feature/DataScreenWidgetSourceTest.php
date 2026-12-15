<?php

namespace Tests\Feature;

use Modules\Dashboard\Support\WidgetQuery;
use Modules\Dashboard\Support\WidgetSources;
use Tests\TestCase;

class DataScreenWidgetSourceTest extends TestCase
{
    private function fakeSource(): void
    {
        app()->instance('widget.data.sources', ['data:orders' => [
            'label' => 'Orders (Data Studio)', 'table' => 'orders', 'mode' => false, 'time' => 'created_at', 'crud' => 'orders', 'multi' => true,
            'sum' => 'Amount', 'sums' => ['amount' => 'Amount', 'tax' => 'Tax'],
            'filters' => ['level' => ['label' => 'Level', 'values' => null]],
            'columns' => ['level' => 'Level', 'amount' => 'Amount'],
            'group_by' => ['day' => 'Day', 'level' => 'Level'],
        ]]);
    }

    private function input(array $over = []): array
    {
        return $over + ['type' => 'chart', 'title' => 'Orders', 'source' => 'data:orders', 'group_by' => 'level', 'aggregate' => 'sum', 'sum_column' => 'tax', 'window' => '7'];
    }

    public function test_screen_is_a_source_and_keeps_several_filter_values_and_sum_column(): void
    {
        $this->fakeSource();
        $d = WidgetSources::sanitize($this->input(['filters' => ['level' => ['info', 'warning', 'info', ''], 'bogus' => ['x']]]));
        $this->assertSame(['info', 'warning'], $d['filters']['level']);
        $this->assertArrayNotHasKey('bogus', $d['filters']);
        $this->assertSame('tax', $d['sum_column']);
        $this->assertSame('sum', $d['aggregate']);
        $this->assertSame('7', $d['window']);
        $this->assertSame('level', $d['group_by']);
    }

    public function test_unknown_sum_column_falls_back_and_unknown_group_is_replaced(): void
    {
        $this->fakeSource();
        $d = WidgetSources::sanitize($this->input(['sum_column' => 'secret', 'group_by' => 'password']));
        $this->assertSame('amount', $d['sum_column']);
        $this->assertSame('day', $d['group_by']);
    }

    public function test_meta_marks_the_source_as_a_data_screen(): void
    {
        $this->fakeSource();
        $m = WidgetSources::meta('live')['data:orders'] ?? null;
        $this->assertNotNull($m);
        $this->assertTrue($m['multi']);
        $this->assertSame('orders', $m['data_screen']);
        $this->assertCount(2, $m['sums']);
    }

    public function test_nobody_signed_in_gets_no_data(): void
    {
        $this->fakeSource();
        $this->assertSame(['error' => true], WidgetQuery::resolve(WidgetSources::sanitize($this->input()) + ['id' => 'x'], 'live'));
    }
}
