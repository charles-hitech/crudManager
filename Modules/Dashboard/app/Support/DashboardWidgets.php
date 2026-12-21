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
            ['id' => 'users_total', 'label' => 'Users', 'type' => 'count', 'section' => 'overview'],
            ['id' => 'companies_total', 'label' => 'Companies', 'type' => 'count', 'section' => 'overview'],
            ['id' => 'activity_today', 'label' => 'Activity today', 'type' => 'count', 'section' => 'overview'],
            ['id' => 'errors_today', 'label' => 'Errors today', 'type' => 'count', 'section' => 'overview'],
            ['id' => 'activity_chart', 'label' => 'Activity - last 7 days', 'type' => 'chart', 'section' => null],
            ['id' => 'recent_activity', 'label' => 'Recent Activity', 'type' => 'table', 'section' => null],
        ];
    }

    /** All widgets (definition + enabled + order), sorted by saved order. @return array<int, array<string,mixed>> */
    public static function config(): array
    {
        $rows = self::allConfig();
        $style = self::style()['cards'];
        $rows = array_map(function ($w) use ($style) {
            if (empty($w['custom'])) {
                $w['default_label'] = $w['label'];
                $w['default_icon'] = self::defaultIcon($w['id']);
                $w['default_tone'] = self::DEFAULT_TONES[$w['id']] ?? null;
                $o = $style[$w['id']] ?? [];
                $w['label'] = $o['title'] ?? $w['label'];
                $w['default_sub'] = self::DEFAULT_SUBS[$w['id']] ?? null;
                $w['sub'] = $o['sub'] ?? $w['default_sub'];
                $w['icon'] = $o['icon'] ?? $w['default_icon'];
                $w['tone'] = $o['tone'] ?? null;
                $w['default_colors'] = self::DEFAULT_COLORS[$w['id']] ?? null;
                $dc = self::DEFAULT_COLORS[$w['id']] ?? null;
                $w['colors'] = $dc ? array_merge($dc, array_intersect_key(is_array($o['colors'] ?? null) ? $o['colors'] : [], $dc)) : null;
                $w['styleable'] = in_array($w['id'], self::styleable(), true);
            }

            return $w;
        }, $rows);

        return array_values($rows);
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
        AppSetting::setMany([self::SETTING_KEY => '', self::STYLE_KEY => '']);
    }

    public const STYLE_KEY = 'dashboard_widget_style';

    /** Default small caption under the number of the headline cards (editable in Settings > Dashboard Widgets). */
    public const DEFAULT_SUBS = [
        'errors_today' => 'need attention',
    ];

    public const DEFAULT_TONES = [
        'users_total' => 'primary', 'companies_total' => 'primary', 'activity_today' => 'success', 'errors_today' => 'danger',
    ];

    /** Default icons of the built-in cards (bootstrap-icons name without "bi-"). */
    public const DEFAULT_ICONS = [
        'users_total' => 'people', 'companies_total' => 'building', 'activity_today' => 'lightning', 'errors_today' => 'exclamation-triangle',
        // tables and charts
        'activity_chart' => 'bar-chart', 'recent_activity' => 'journal-text',
    ];

    /** Default colours of the chart widgets (editable): id => [key => hex]. */
    public const DEFAULT_COLORS = [
        'activity_chart' => ['ok' => '#10b981', 'bad' => '#ef4444'],
    ];

    /** Default block headings of the dashboard blocks. */
    public const BLOCKS = ['overview' => 'Overview'];

    /** Saved edits: ['cards' => [id => [title?, icon?, tone?]], 'blocks' => [overview?]]. */
    public static function style(): array
    {
        $raw = json_decode((string) AppSetting::get(self::STYLE_KEY, ''), true);
        $raw = is_array($raw) ? $raw : [];

        return ['cards' => is_array($raw['cards'] ?? null) ? $raw['cards'] : [], 'blocks' => is_array($raw['blocks'] ?? null) ? $raw['blocks'] : []];
    }

    /** Block keys in display order: the saved order, keys it misses appended, unknown ones dropped. @return list<string> */
    public static function blockOrder(): array
    {
        $raw = AppSetting::get(self::STYLE_KEY, '');
        $saved = json_decode((string) $raw, true)['order'] ?? [];

        return self::normaliseOrder(is_array($saved) ? $saved : []);
    }

    /** @param array<int,mixed> $order @return list<string> */
    public static function normaliseOrder(array $order): array
    {
        $keys = array_keys(self::BLOCKS);
        $out = array_values(array_unique(array_filter($order, fn ($k) => in_array($k, $keys, true))));

        return array_values(array_merge($out, array_diff($keys, $out)));
    }

    /** Heading of each block (default unless edited). @return array<string,string> */
    public static function blockTitles(): array
    {
        $b = self::style()['blocks'];

        $out = [];
        foreach (self::BLOCKS as $k => $default) {
            $out[$k] = trim((string) ($b[$k] ?? '')) ?: $default;
        }

        return $out;
    }

    /** Built-in card ids that can be restyled (the count cards). */
    public static function styleable(): array
    {
        return array_values(array_filter(array_column(self::builtIn(), 'id'), fn ($id) => isset(self::DEFAULT_ICONS[$id])));
    }

    public static function defaultIcon(string $id): ?string
    {
        return self::DEFAULT_ICONS[$id] ?? null;
    }

    /** @param array<string, array{title?:?string,icon?:?string,tone?:?string}> $cards @param array{overview?:?string} $blocks */
    public static function saveStyle(array $cards, array $blocks, ?array $order = null): void
    {
        $clean = [];
        foreach ($cards as $id => $c) {
            $colors = [];
            foreach (self::DEFAULT_COLORS[$id] ?? [] as $k => $def) {
                $v = strtolower(trim((string) ($c['colors'][$k] ?? '')));
                if (preg_match('/^#[0-9a-f]{6}$/', $v) && $v !== $def) {
                    $colors[$k] = $v;
                }
            }
            $c = array_filter(['colors' => $colors, 'title' => trim((string) ($c['title'] ?? '')), 'sub' => trim((string) ($c['sub'] ?? '')), 'icon' => $c['icon'] ?? null, 'tone' => $c['tone'] ?? null], fn ($v) => $v !== null && $v !== '' && $v !== []);
            if ($c) {
                $clean[$id] = $c;
            }
        }
        $b = array_filter(array_map(fn ($v) => trim((string) $v), array_intersect_key($blocks, self::BLOCKS)), fn ($v) => $v !== '');
        AppSetting::setMany([self::STYLE_KEY => json_encode(['cards' => $clean, 'blocks' => $b, 'order' => self::normaliseOrder($order ?? self::blockOrder())])]);
    }
}
