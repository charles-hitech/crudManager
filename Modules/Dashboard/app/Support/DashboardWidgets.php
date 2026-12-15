<?php

namespace Modules\Dashboard\Support;

use Modules\Settings\Models\AppSetting;

/**
 * Registry of dashboard widgets plus the saved on/off + order (global, stored in app_settings).
 * New widgets added to {@see self::definitions()} appear automatically for existing installs.
 */
class DashboardWidgets
{
    public const SETTING_KEY = 'dashboard_widgets';

    public const GROUPS = ['count' => 'Count blocks', 'table' => 'Tables & lists', 'chart' => 'Charts'];

    public const CUSTOM_KEY = 'dashboard_custom_widgets';

    /** UI-built widgets (see WidgetSources), keyed by id ("custom_xxxx"). @return array<string, array<string,mixed>> */
    public static function customDefs(): array
    {
        $raw = json_decode((string) AppSetting::get(self::CUSTOM_KEY, ''), true);
        if (! is_array($raw)) {
            return [];
        }

        return collect($raw)->filter(fn ($d) => is_array($d) && isset($d['id'], $d['type'], $d['title']))->keyBy('id')->all();
    }

    /** @param array<string, array<string,mixed>> $defs */
    public static function saveCustomDefs(array $defs): void
    {
        AppSetting::setMany([self::CUSTOM_KEY => json_encode(array_values($defs))]);
    }

    /** @return array<int, array{id:string,label:string,type:string,section:?string}> in default order (built-in, then custom) */
    public static function definitions(): array
    {
        $custom = [];
        foreach (self::customDefs() as $id => $d) {
            $custom[] = ['id' => $id, 'label' => $d['title'], 'type' => $d['type'], 'section' => null, 'custom' => true];
        }

        return array_merge(self::builtIn(), $custom);
    }

    private static function builtIn(): array
    {
        return [
            ['id' => 'recent_activity', 'label' => 'Recent Activity', 'type' => 'table', 'section' => null],
        ];
    }

    /** UI-built widgets on the removed ERPLY / Shopify sources (shopify, sync_log, sync_state) are never listed. */
    private static function isRemovedSourceWidget(array $def): bool
    {
        return in_array($def['def']['source'] ?? null, ['shopify', 'sync_log', 'sync_state'], true);
    }

    /** All widgets (definition + enabled + order), sorted by saved order. @return array<int, array<string,mixed>> */
    public static function config(): array
    {
        return array_values(array_filter(self::allConfig(), fn ($w) => ! self::isRemovedSourceWidget($w)));
    }

    private static function allConfig(): array
    {
        $saved = json_decode((string) AppSetting::get(self::SETTING_KEY, ''), true);
        $saved = is_array($saved) ? collect($saved)->keyBy('id') : collect();

        $rows = [];
        $customs = self::customDefs();
        foreach (self::definitions() as $i => $def) {
            $s = $saved->get($def['id']);
            if (! empty($def['custom'])) {
                $def['def'] = $customs[$def['id']] ?? null; // full definition, for the edit form
            }
            $rows[] = $def + [
                'enabled' => $s ? (bool) ($s['enabled'] ?? true) : true,
                'order' => $s ? (int) ($s['order'] ?? $i) : $i,
                '_i' => $i,
            ];
        }
        usort($rows, fn ($a, $b) => [$a['order'], $a['_i']] <=> [$b['order'], $b['_i']]);

        return array_map(function ($r) {
            unset($r['_i']);

            return $r;
        }, $rows);
    }

    /** Enabled widget ids, in display order. @return array<int,string> */
    public static function enabledIds(): array
    {
        return array_values(array_map(fn ($w) => $w['id'], array_filter(self::config(), fn ($w) => $w['enabled'])));
    }

    public static function ids(): array
    {
        return array_column(self::definitions(), 'id');
    }

    /** @param array<int, array{id:string,enabled:bool}> $items in the desired order */
    public static function save(array $items): void
    {
        $out = [];
        foreach (array_values($items) as $order => $it) {
            $out[] = ['id' => $it['id'], 'enabled' => (bool) $it['enabled'], 'order' => $order];
        }
        AppSetting::setMany([self::SETTING_KEY => json_encode($out)]);
    }

    public static function reset(): void
    {
        AppSetting::setMany([self::SETTING_KEY => '']);
    }
}
