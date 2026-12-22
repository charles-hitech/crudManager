<?php

namespace Modules\Dashboard\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Support\CompanyDB;
use Modules\Settings\Models\CrudWidget;
use Modules\Settings\Services\CrudRuntime;

/**
 * Whitelist of what a UI-built dashboard widget may read. Widgets never carry SQL: they only pick a source,
 * filter fields, columns and group-bys declared here, and {@see WidgetQuery} builds the query from them.
 */
class WidgetSources
{
    public const ICONS = ['bar-chart', 'graph-up', 'arrow-repeat', 'check-circle', 'x-circle', 'exclamation-triangle', 'box-seam', 'boxes', 'bag', 'people', 'truck', 'shop', 'clock-history', 'journal-text', 'lightning', 'geo-alt', 'receipt', 'cash-coin', 'cart-check', 'shop-window', 'bag-check', 'hourglass-split', 'check2-circle', 'person-lines-fill', 'database', 'cloud-download', 'cloud-upload', 'currency-dollar', 'clipboard-data'];

    public const TONES = ['primary', 'success', 'warning', 'danger'];

    /**
     * One source per active Data Studio screen that switched Analytics on (its Analytics settings decide the fields).
     * Remembered for the request. @return array<string, array<string,mixed>>
     */
    public static function dataScreens(): array
    {
        if (app()->bound('widget.data.sources')) {
            return app('widget.data.sources');
        }
        $out = [];
        try {
            foreach (CrudWidget::where('is_active', true)->orderBy('title')->get() as $w) {
                if (! ($w->config['analytics']['enabled'] ?? false)) {
                    continue;
                }
                try {
                    $out['data:'.$w->slug] = (new CrudRuntime($w))->widgetSource();
                } catch (\Throwable) {
                    // a screen whose table is gone is simply not offered
                }
            }
        } catch (\Throwable) {
            $out = [];
        }
        app()->instance('widget.data.sources', $out);

        return $out;
    }

    public static function dataScreen(string $source): ?CrudWidget
    {
        return str_starts_with($source, 'data:') ? CrudWidget::where('slug', substr($source, 5))->where('is_active', true)->first() : null;
    }

    /** Every source is always usable (kept so callers can ask). */
    public static function available(array $src): bool
    {
        return true;
    }

    /** @return array<string, array<string,mixed>> */
    public static function all(): array
    {
        return self::dataScreens() + [
            'activity_log' => [
                'label' => 'Activity log', 'table' => 'activity_log', 'mode' => false, 'time' => 'created_at', 'sum' => null,
                'filters' => [
                    'level' => ['label' => 'Level', 'values' => ['info', 'warning', 'error', 'debug']],
                    'category' => ['label' => 'Category', 'values' => null],
                ],
                'columns' => ['created_at' => 'Time', 'level' => 'Level', 'category' => 'Category', 'message' => 'Message'],
                'group_by' => ['day' => 'Day', 'level' => 'Level', 'category' => 'Category'],
            ],
        ];
    }

    public static function get(string $source): ?array
    {
        return self::all()[$source] ?? null;
    }

    /** Metadata the settings form builds itself from (adds the distinct values of free-text filters). */
    public static function meta(string $mode): array
    {
        $out = [];
        foreach (self::all() as $key => $s) {
            if (! self::available($s)) {
                continue; // not offered in the form
            }
            $filters = [];
            $rt = isset($s['crud']) && ($w = self::dataScreen($key)) ? new CrudRuntime($w) : null;
            foreach ($s['filters'] as $f => $spec) {
                if ($rt) {
                    $opts = $rt->widgetFilterOptions($f);
                    $filters[] = ['key' => $f, 'label' => $spec['label'], 'values' => array_column($opts, 'value'), 'options' => $opts];

                    continue;
                }
                $values = $spec['values'];
                if ($values === null && $s['table']) {
                    try {
                        $q = ($s['table'] === 'activity_log' ? CompanyDB::table($s['table']) : DB::table($s['table']))->whereNotNull($f)->where($f, '!=', '');
                        if ($s['mode']) {
                            $q->where('mode', $mode);
                        }
                        $values = $q->distinct()->orderBy($f)->limit(50)->pluck($f)->map(fn ($v) => (string) $v)->all();
                    } catch (\Throwable) {
                        $values = [];
                    }
                }
                $filters[] = ['key' => $f, 'label' => $spec['label'], 'values' => $values ?? []];
            }
            $out[$key] = [
                'label' => $s['label'],
                'group' => $s['group'] ?? (isset($s['crud']) ? 'Data Studio screens' : 'Logs'),
                'link' => $s['link'] ?? null,
                'filters' => $filters,
                'columns' => collect($s['columns'])->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values()->all(),
                'group_by' => collect($s['group_by'])->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values()->all(),
                'sum' => $s['sum'],
                'sums' => collect($s['sums'] ?? [])->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values()->all(),
                'multi' => (bool) ($s['multi'] ?? false),
                'data_screen' => $s['crud'] ?? null,
                'blocks' => $s['blocks'] ?? null, 'style' => $s['style'] ?? 'bar', 'rows' => $s['rows'] ?? 8, 'first_sum' => array_key_first($s['sums'] ?? []),
                'metrics' => collect($s['metrics'] ?? [])->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values()->all(),
                'timed' => (bool) $s['time'],
            ];
        }

        return $out;
    }

    /**
     * Validate form input against the whitelist and return a clean definition (without id).
     *
     * @throws ValidationException
     */
    public static function sanitize(array $in): array
    {
        $sources = self::all();
        $v = Validator::make($in, [
            'type' => ['required', Rule::in(['count', 'table', 'chart'])],
            'title' => ['required', 'string', 'max:60'],
            'source' => ['required', Rule::in(array_keys($sources))],
            'filters' => ['nullable', 'array'],
            'columns' => ['nullable', 'array'],
            'group_by' => ['nullable', 'string'],
            'window' => ['nullable', Rule::in(['0', '1', '7', '14', '30', 0, 1, 7, 14, 30])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
            'aggregate' => ['nullable', Rule::in(['count', 'sum'])],
            'sum_column' => ['nullable', 'string', 'max:64'],
            'metric' => ['nullable', 'string'],
            'style' => ['nullable', Rule::in(['bar', 'donut'])],
            'icon' => ['nullable', Rule::in(self::ICONS)],
            'tone' => ['nullable', Rule::in(self::TONES)],
            'size' => ['nullable', Rule::in(['half', 'full'])],
            // Internal links only ("/logs"), never an external URL.
            'link' => ['nullable', 'string', 'max:120', 'regex:#^/(?!/)[A-Za-z0-9/_\-?=&.]*$#'],
        ]);
        $v->validate();

        $src = $sources[$in['source']];
        $def = [
            'type' => $in['type'],
            'title' => trim($in['title']),
            'source' => $in['source'],
            'icon' => $in['icon'] ?? 'bar-chart',
            'tone' => $in['tone'] ?? 'primary',
            'size' => $in['size'] ?? 'half',
            'link' => ($in['link'] ?? '') ?: null,
            'window' => (string) ($in['window'] ?? '0'),
            'limit' => (int) ($in['limit'] ?? 8),
            'aggregate' => ($in['aggregate'] ?? 'count') === 'sum' && $src['sum'] ? 'sum' : 'count',
            'style' => $in['style'] ?? 'bar',
            'filters' => [],
            'columns' => [],
            'group_by' => null,
            'metric' => null,
            'sum_column' => null,
        ];
        if ($src['sums'] ?? null) {
            $def['sum_column'] = isset($src['sums'][$in['sum_column'] ?? '']) ? $in['sum_column'] : array_key_first($src['sums']);
        }
        if (! $src['time']) {
            $def['window'] = '0';
        }

        foreach ((array) ($in['filters'] ?? []) as $field => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $spec = $src['filters'][$field] ?? null;
            if ($spec && ! empty($src['multi']) && is_array($value)) {
                // Data Studio sources take several values per filter
                $list = array_values(array_unique(array_filter(array_map('strval', array_filter($value, 'is_scalar')), fn ($x) => $x !== '' && mb_strlen($x) <= 60)));
                if ($list) {
                    $def['filters'][$field] = array_slice($list, 0, 40);
                }

                continue;
            }
            if (! $spec || ! is_scalar($value) || mb_strlen((string) $value) > 60) {
                continue;
            }
            if (is_array($spec['values']) && ! in_array((string) $value, $spec['values'], true)) {
                continue;
            }
            $def['filters'][$field] = (string) $value;
        }

        $cols = array_values(array_filter((array) ($in['columns'] ?? []), fn ($c) => is_string($c) && isset($src['columns'][$c])));
        $def['columns'] = $cols ?: array_slice(array_keys($src['columns']), 0, 4);

        $group = $in['group_by'] ?? null;
        $def['group_by'] = ($group && isset($src['group_by'][$group])) ? $group : array_key_first($src['group_by']);

        $metric = $in['metric'] ?? null;
        $def['metric'] = ($metric && isset(($src['metrics'] ?? [])[$metric])) ? $metric : 'total';

        return $def;
    }
}
