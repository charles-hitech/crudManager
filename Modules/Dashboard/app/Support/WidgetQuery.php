<?php

namespace Modules\Dashboard\Support;

use Illuminate\Support\Facades\DB;
use Modules\Core\Support\CompanyDB;
use Modules\MenuManagement\Services\MenuAccessService;
use Modules\Settings\Services\CrudRuntime;
use Modules\Settings\Services\DataScreenMenu;

/** Resolves a UI-built widget definition into display data using only {@see WidgetSources}. Never throws. */
class WidgetQuery
{
    /** @return array<string,mixed> {value} | {columns, rows} | {items:[{label,value}]} or {error:true} */
    public static function resolve(array $d, string $mode): array
    {
        try {
            $src = WidgetSources::get($d['source'] ?? '');
            if (! $src) {
                return ['error' => true];
            }

            if (isset($src['crud'])) {
                return self::dataScreen($d);
            }

            return self::table($d, $src, $mode);
        } catch (\Throwable) {
            return ['error' => true];
        }
    }

    /** A Data Studio screen as a widget source: only for people who may open that screen. */
    private static function dataScreen(array $d): array
    {
        $w = WidgetSources::dataScreen((string) $d['source']);
        $user = auth()->user();
        if (! $w || ! $user || ! app(MenuAccessService::class)->canRead($user, $w->menu_key ?: DataScreenMenu::keyFor($w->slug))) {
            return ['error' => true];
        }

        return (new CrudRuntime($w))->widgetData($d);
    }

    private static function table(array $d, array $src, string $mode): array
    {
        $q = (in_array($src['table'], ['sync_log', 'sync_state', 'activity_log'], true) ? CompanyDB::table($src['table']) : DB::table($src['table']));
        if ($src['mode']) {
            $q->where('mode', $mode);
        }
        foreach (($d['filters'] ?? []) as $field => $value) {
            if (isset($src['filters'][$field])) {
                $q->where($field, $value);
            }
        }
        $window = (int) ($d['window'] ?? 0);
        if ($window > 0) {
            $q->where($src['time'], '>=', now()->subDays($window - 1)->startOfDay());
        }

        if ($d['type'] === 'count') {
            $sum = ($d['aggregate'] ?? 'count') === 'sum' && $src['sum'];

            return ['value' => $sum ? (int) $q->sum($src['sum']) : $q->count()];
        }

        if ($d['type'] === 'table') {
            $cols = array_values(array_filter($d['columns'] ?? [], fn ($c) => isset($src['columns'][$c])));
            $cols = $cols ?: array_slice(array_keys($src['columns']), 0, 4);
            $rows = $q->orderByDesc($src['time'])->limit(max(1, min(20, (int) ($d['limit'] ?? 8))))->get($cols)
                ->map(fn ($r) => collect((array) $r)->map(fn ($v) => is_string($v) && mb_strlen($v) > 80 ? mb_substr($v, 0, 77).'...' : $v)->all())->all();

            return ['columns' => collect($cols)->map(fn ($c) => ['key' => $c, 'label' => $src['columns'][$c]])->all(), 'rows' => $rows];
        }

        // chart
        $group = $d['group_by'] ?? null;
        abort_unless($group && isset($src['group_by'][$group]), 422);
        $value = ($d['aggregate'] ?? 'count') === 'sum' && $src['sum'] ? 'SUM('.$src['sum'].')' : 'COUNT(*)';

        if ($group === 'day') {
            $rows = $q->selectRaw('DATE('.$src['time'].") as k, {$value} as v")->groupBy('k')->orderBy('k')->get()->pluck('v', 'k');
            $days = $window > 0 ? $window : 14;
            $items = collect(range($days - 1, 0))->map(function ($ago) use ($rows) {
                $day = now()->subDays($ago);

                return ['label' => $day->format('D j'), 'value' => (int) ($rows[$day->toDateString()] ?? 0)];
            })->all();
        } else {
            $items = $q->selectRaw("{$group} as k, {$value} as v")->groupBy('k')->orderByDesc('v')->limit(12)->get()
                ->map(fn ($r) => ['label' => (string) ($r->k ?? '—'), 'value' => (int) $r->v])->all();
        }

        return ['items' => $items];
    }
}
