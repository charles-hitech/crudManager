<?php

namespace Modules\Dashboard\Http\Controllers;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Modules\Core\Services\ModeManager;
use Modules\Core\Support\CompanyDB;
use Modules\Dashboard\Support\DashboardWidgets;
use Modules\Dashboard\Support\WidgetQuery;
use Modules\Settings\Models\AppSetting;

/**
 * Ports templates/dashboard.php. The ERPLY / Shopify widgets (connection, sync totals, push status, sync runs) were
 * removed together with those integrations; the props the page still declares are sent empty.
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

        $recentLogs = $on('recent_activity') ? CompanyDB::table('activity_log')->orderByDesc('created_at')->limit(8)->get() : [];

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
            'syncRuns' => [],
            'todayStats' => ['total' => 0, 'success' => 0, 'failed' => 0],
            'recentLogs' => $recentLogs,
            'syncStates' => [],
            'erplyConnected' => false,
            'erplyCompany' => 'N/A',
            'shopifyVersionAlert' => null,
            'shopify' => ['connected' => false, 'shop' => null, 'totals' => [], 'entities' => []],
        ]);
    }
}
