<?php

namespace Modules\Dashboard\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Inertia\Inertia;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Services\ModeManager;
use Modules\Core\Support\CompanyDB;
use Modules\Dashboard\Support\DashboardWidgets;
use Modules\Dashboard\Support\WidgetQuery;
use Modules\Settings\Models\AppSetting;

/**
 * Generic dashboard: users / companies / activity counters, an activity chart, recent activity and the custom widgets.
 */
class DashboardController extends Controller
{
    public function index(ModeManager $modeManager)
    {
        $mode = $modeManager->getActiveMode();

        // Widgets switched on in Settings -> Dashboard Widgets; queries for hidden widgets are skipped.
        $enabled = DashboardWidgets::enabledIds();
        $on = fn (string ...$ids) => (bool) array_intersect($ids, $enabled);
        $customs = array_intersect_key(DashboardWidgets::customDefs(), array_flip($enabled)); // enabled UI-built widgets

        // Auto refresh is managed on the Settings page (global, same for every company).
        $autoRefresh = AppSetting::get('dashboard_auto_refresh');
        $refreshSeconds = (int) AppSetting::get('dashboard_refresh_seconds');

        return Inertia::render('Dashboard::Index', [
            'pageTitle' => 'Dashboard',
            'autoRefresh' => $autoRefresh === null ? true : $autoRefresh === '1',
            'refreshSeconds' => max(5, min(300, $refreshSeconds ?: 10)),
            'widgets' => $enabled,
            'customWidgets' => array_values($customs),
            'customData' => $customs ? collect($customs)->map(fn ($d) => WidgetQuery::resolve($d, $mode))->all() : (object) [],
            'widgetStyle' => ['cards' => (object) DashboardWidgets::style()['cards'], 'blocks' => DashboardWidgets::blockTitles(), 'order' => DashboardWidgets::blockOrder()],
            'stats' => $this->stats($on),
            'activityRuns' => $on('activity_chart') ? $this->activityRuns() : [],
            'recentLogs' => $on('recent_activity') ? CompanyDB::table('activity_log')->orderByDesc('created_at')->limit(8)->get() : [],
        ]);
    }

    /** Headline counters (only the enabled ones are queried); a failing query shows 0, never breaks the page. */
    private function stats(\Closure $on): array
    {
        $out = ['users' => 0, 'companies' => 0, 'activityToday' => 0, 'errorsToday' => 0];
        try {
            $company = app(CurrentCompany::class);
            if ($on('users_total')) {
                $current = $company->hasContext() ? $company->current() : null;
                $out['users'] = $current ? (int) $current->users()->count() : (int) User::query()->count();
            }
            if ($on('companies_total')) {
                $out['companies'] = $company->allowed()->count();
            }
        } catch (\Throwable) {
            // keep the zeros
        }
        try {
            if ($on('activity_today', 'errors_today')) {
                $row = CompanyDB::table('activity_log')
                    ->selectRaw("COUNT(*) as total, SUM(CASE WHEN level = 'error' THEN 1 ELSE 0 END) as errors")
                    ->whereDate('created_at', now())
                    ->first();
                $out['activityToday'] = (int) ($row->total ?? 0);
                $out['errorsToday'] = (int) ($row->errors ?? 0);
            }
        } catch (\Throwable) {
            // keep the zeros
        }

        return $out;
    }

    /** Normal / error activity entries per day for the last 7 days (oldest first). */
    private function activityRuns(): array
    {
        try {
            $rows = CompanyDB::table('activity_log')->where('created_at', '>=', now()->subDays(6)->startOfDay())
                ->selectRaw("DATE(created_at) as d, SUM(CASE WHEN level = 'error' THEN 0 ELSE 1 END) as ok, SUM(CASE WHEN level = 'error' THEN 1 ELSE 0 END) as bad")
                ->groupBy('d')->get()->keyBy('d');
        } catch (\Throwable) {
            $rows = collect();
        }

        return collect(range(6, 0))->map(function ($ago) use ($rows) {
            $day = now()->subDays($ago);
            $r = $rows->get($day->toDateString());

            return ['date' => $day->format('D j'), 'ok' => (int) ($r->ok ?? 0), 'bad' => (int) ($r->bad ?? 0)];
        })->values()->all();
    }
}
