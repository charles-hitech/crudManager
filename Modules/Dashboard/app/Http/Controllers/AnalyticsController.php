<?php

namespace Modules\Dashboard\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Core\Services\ModeManager;
use Modules\Dashboard\Support\AnalyticsQuery;
use Modules\MenuManagement\Services\MenuAccessService;
use Modules\Settings\Models\CrudWidget;
use Modules\Settings\Services\CrudRuntime;
use Modules\Settings\Services\DataScreenMenu;

/**
 * Analytics Report: sync outcomes from sync_log, filtered by module (ERPLY / Shopify) and a time range
 * (default last 24 hours). The numbers come from AnalyticsQuery, shared with the CSV export and the Voice agent.
 */
class AnalyticsController extends Controller
{
    /**
     * Data Studio screens that switched "Show in Analytics" on and that this user may open (the screen's own menu
     * permission, on top of the Analytics permission).
     *
     * @return list<array{widget:CrudWidget,slug:string,label:string}>
     */
    private function dataScreens(Request $request): array
    {
        $access = app(MenuAccessService::class);
        $out = [];
        foreach (CrudWidget::where('is_active', true)->orderBy('title')->get() as $w) {
            if (! ($w->config['analytics']['enabled'] ?? false)) {
                continue;
            }
            if (! $access->canRead($request->user(), $w->menu_key ?: DataScreenMenu::keyFor($w->slug))) {
                continue;
            }
            $out[] = ['widget' => $w, 'slug' => $w->slug, 'label' => (string) ($w->config['analytics']['label'] ?? '') ?: $w->title];
        }

        return $out;
    }

    /** @return array{screens:list<array>,screen:?string,filters:array<string,list<string>>,report:?array} */
    private function dataPayload(Request $request, $from, $to): array
    {
        $screens = $this->dataScreens($request);
        $slug = (string) $request->query('screen', '');
        $pick = collect($screens)->firstWhere('slug', $slug) ?? ($screens[0] ?? null);
        // f[column][]=a&f[column][]=b : several values per filter (a single f[column]=a also works)
        $filters = collect((array) $request->query('f', []))
            ->map(fn ($v) => array_values(array_filter(array_map('strval', array_filter((array) $v, 'is_scalar')), fn ($x) => $x !== '')))
            ->filter()->all();
        $report = null;
        if ($pick) {
            $rt = new CrudRuntime($pick['widget']);
            $report = $rt->report($from, $to, $filters) + ['title' => $pick['label']];
        }

        return [
            'screens' => array_map(fn ($s) => ['slug' => $s['slug'], 'label' => $s['label']], $screens),
            'screen' => $pick['slug'] ?? null, 'filters' => $filters, 'report' => $report,
        ];
    }

    public function index(Request $request, ModeManager $modeManager)
    {
        $q = new AnalyticsQuery($modeManager->getActiveMode());
        $module = AnalyticsQuery::module($request->query('module'));
        [$range, $from, $to] = AnalyticsQuery::window($request);
        [$prevFrom, $prevTo] = AnalyticsQuery::previous($from, $to);

        return Inertia::render('Dashboard::Analytics', [
            'pageTitle' => 'Analytics Report',
            'filters' => [
                'module' => $module,
                'range' => $range,
                'from' => $from->format('Y-m-d\TH:i'),
                'to' => $to->format('Y-m-d\TH:i'),
                'label' => AnalyticsQuery::label($range, $from, $to),
            ],
            'modules' => $q->perModule($from, $to),
            'overall' => $q->summary($module, $from, $to),
            'previous' => $q->summary($module, $prevFrom, $prevTo),
            'flows' => $q->flows($module, $from, $to),
            'entities' => $q->entities($module, $from, $to),
            'trend' => $q->trend($module, $from, $to),
            'topErrors' => $q->topErrors($module, $from, $to),
            'recentFailures' => $q->recentFailures($module, $from, $to),
            'data' => $module === 'data' ? $this->dataPayload($request, $from, $to) : null,
            'dataCount' => count($this->dataScreens($request)),
            'lastSyncAt' => $q->lastSyncAt(),
            'generatedAt' => now()->format('H:i'),
        ]);
    }

    /** CSV of the selected Data Studio screen's report (total, sums, trend, breakdowns). */
    private function exportData(Request $request, $from, $to)
    {
        $d = $this->dataPayload($request, $from, $to);
        abort_unless($d['report'], 404, 'No data screen is added to Analytics.');
        $r = $d['report'];

        return response()->streamDownload(function () use ($r, $d, $from, $to) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Screen', 'From', 'To', 'Section', 'Label', 'Value']);
            $head = [$r['title'], $from->toDateTimeString(), $to->toDateTimeString()];
            fputcsv($out, [...$head, 'Total', 'Rows', $r['total']]);
            foreach ($r['sums'] as $s) {
                fputcsv($out, [...$head, 'Sum', $s['label'], $s['value']]);
            }
            foreach (($r['trend']['points'] ?? []) as $p) {
                fputcsv($out, [...$head, 'Trend', $p['title'], $p['n']]);
            }
            foreach ($r['groups'] as $g) {
                foreach ($g['items'] as $i) {
                    fputcsv($out, [...$head, 'By '.$g['label'], $i['label'], $i['n']]);
                }
            }
            fclose($out);
        }, 'analytics-data-'.($d['screen'] ?? 'screen').'-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** CSV of the entity breakdown for the current filter. */
    public function export(Request $request, ModeManager $modeManager)
    {
        $q = new AnalyticsQuery($modeManager->getActiveMode());
        $module = AnalyticsQuery::module($request->query('module'));
        [, $from, $to] = AnalyticsQuery::window($request);
        if ($module === 'data') {
            return $this->exportData($request, $from, $to);
        }
        $rows = $q->entities($module, $from, $to);

        return response()->streamDownload(function () use ($rows, $module, $from, $to) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Module', 'From', 'To', 'Entity', 'Total', 'Success', 'Failed', 'Pending', 'Skipped', 'Retried', 'Success rate %', 'Last sync']);
            foreach ($rows as $r) {
                fputcsv($out, [
                    $module, $from->toDateTimeString(), $to->toDateTimeString(), $r['entity'], $r['total'], $r['success'], $r['failed'],
                    $r['pending'], $r['skipped'], $r['retried'], $r['total'] ? round($r['success'] / $r['total'] * 100, 1) : 0, $r['last_at'],
                ]);
            }
            fclose($out);
        }, 'analytics-'.$module.'-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }
}
