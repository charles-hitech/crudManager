<?php

namespace Tests\Feature;

use App\Models\User;
use Modules\Settings\Services\CrudSchemaMapper;
use Tests\TestCase;

class CrudAnalyticsConfigTest extends TestCase
{
    private const COLS = [
        ['name' => 'created_at', 'field_type' => 'datetime'],
        ['name' => 'level', 'field_type' => 'select'],
        ['name' => 'message', 'field_type' => 'text'],
        ['name' => 'amount', 'field_type' => 'number'],
        ['name' => 'active', 'field_type' => 'switch'],
    ];

    public function test_default_is_off_and_empty(): void
    {
        $this->assertSame(CrudSchemaMapper::ANALYTICS_DEFAULT, CrudSchemaMapper::sanitizeAnalytics([], self::COLS, null, 'orders'));
    }

    public function test_only_fitting_column_types_are_kept(): void
    {
        $r = CrudSchemaMapper::sanitizeAnalytics([
            'enabled' => true, 'label' => ' Orders ', 'date' => 'level',
            'group' => ['level', 'amount', 'nope', 'level', 'message', 'active', 'created_at'],
            'sum' => ['amount', 'level'], 'filters' => ['level', 'message', 'active'],
        ], self::COLS, null, 'orders');
        $this->assertTrue($r['enabled']);
        $this->assertSame('Orders', $r['label']);
        $this->assertSame('', $r['date']); // a select column is no date column
        $this->assertSame(['level', 'message', 'active'], $r['group']); // max 3, number/date/unknown dropped, no duplicates
        $this->assertSame(['amount'], $r['sum']);
        $this->assertSame(['level', 'active'], $r['filters']);
    }

    public function test_status_column_can_be_a_breakdown_and_filter(): void
    {
        $cols = [['name' => 'state', 'field_type' => 'number'], ['name' => 'created_at', 'field_type' => 'date']];
        $r = CrudSchemaMapper::sanitizeAnalytics(['date' => 'created_at', 'group' => ['state'], 'filters' => ['state']], $cols, ['column' => 'state', 'values' => []], 'orders');
        $this->assertSame('created_at', $r['date']);
        $this->assertSame(['state'], $r['group']);
        $this->assertSame(['state'], $r['filters']);
    }

    public function test_report_blocks_and_style_are_sanitized(): void
    {
        $r = CrudSchemaMapper::sanitizeAnalytics(['blocks' => ['count' => false, 'table' => 0], 'style' => 'pie', 'rows' => 99], self::COLS, null, 'orders');
        $this->assertSame(['count' => false, 'chart' => true, 'table' => false], $r['blocks']);
        $this->assertSame('bar', $r['style']);
        $this->assertSame(20, $r['rows']);
        $this->assertSame('donut', CrudSchemaMapper::sanitizeAnalytics(['style' => 'donut', 'rows' => 1], self::COLS, null, 'orders')['style']);
    }

    public function test_data_tab_renders_for_a_signed_in_user(): void
    {
        $u = User::query()->get()->first(fn ($x) => $x->isSuperAdmin());
        if (! $u) {
            $this->markTestSkipped('No super admin in the test database.');
        }
        $r = $this->actingAs($u)->get('/analytics?module=data');
        $r->assertOk();
        $props = $r->viewData('page')['props'] ?? [];
        $this->assertSame('data', $props['filters']['module'] ?? null);
        $this->assertArrayHasKey('screens', $props['data'] ?? []);
    }
}
