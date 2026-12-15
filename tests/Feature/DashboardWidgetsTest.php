<?php

namespace Tests\Feature;

use Illuminate\Validation\ValidationException;
use Modules\Dashboard\Support\DashboardWidgets;
use Modules\Dashboard\Support\WidgetSources;
use Tests\TestCase;

class DashboardWidgetsTest extends TestCase
{
    public function test_every_widget_has_unique_id_and_known_type(): void
    {
        $defs = DashboardWidgets::definitions();
        $this->assertSame(count($defs), count(array_unique(array_column($defs, 'id'))));
        foreach ($defs as $d) {
            $this->assertArrayHasKey($d['type'], DashboardWidgets::GROUPS);
        }
    }

    public function test_sanitize_keeps_only_whitelisted_fields(): void
    {
        $def = WidgetSources::sanitize([
            'type' => 'table', 'title' => ' Errors ', 'source' => 'activity_log',
            'filters' => ['level' => 'error', 'password' => 'x', 'category' => 'cron'],
            'columns' => ['message', 'created_at', 'user_id', 'ip_address'],
            'limit' => 5, 'link' => '/logs',
        ]);
        $this->assertSame('Errors', $def['title']);
        $this->assertSame(['level' => 'error', 'category' => 'cron'], $def['filters']);
        $this->assertSame(['message', 'created_at'], $def['columns']);
    }

    public function test_sanitize_drops_bad_filter_values_and_defaults_columns(): void
    {
        $def = WidgetSources::sanitize(['type' => 'table', 'title' => 'T', 'source' => 'activity_log', 'filters' => ['level' => 'nope']]);
        $this->assertSame([], $def['filters']);
        $this->assertNotEmpty($def['columns']);
    }

    public function test_sanitize_rejects_unknown_source_and_external_links(): void
    {
        foreach ([
            ['type' => 'count', 'title' => 'x', 'source' => 'users'],
            ['type' => 'count', 'title' => 'x', 'source' => 'activity_log', 'link' => 'https://evil.example'],
            ['type' => 'count', 'title' => 'x', 'source' => 'activity_log', 'link' => '//evil.example'],
            ['type' => 'count', 'title' => 'x', 'source' => 'activity_log', 'limit' => 500],
        ] as $bad) {
            try {
                WidgetSources::sanitize($bad);
                $this->fail('expected validation failure: '.json_encode($bad));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_definitions_only_use_known_widget_types(): void
    {
        $types = array_unique(array_column(DashboardWidgets::definitions(), 'type'));
        sort($types);
        $this->assertSame(['table'], $types); // the count and chart widgets were all ERPLY / Shopify sync widgets
    }
}
