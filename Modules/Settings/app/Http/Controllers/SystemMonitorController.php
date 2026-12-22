<?php

namespace Modules\Settings\Http\Controllers;

use App\Console\Commands\MonitorBroadcast;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\SecurityStore;
use Modules\Settings\Services\SystemMonitor;
use Modules\Settings\Services\UiMigrator;

/** Super admin only, view-only: server, disk, cron and database information. No action changes anything. */
class SystemMonitorController extends Controller
{
    /** Summary (default page). Each tab is its own page and loads only its own data. */
    public function index(Request $request)
    {
        return $this->page($request, 'Summary', SystemMonitor::forSummary($request->boolean('fresh')), ['project' => Inertia::defer(fn () => SystemMonitor::project())]);
    }

    public function server(Request $request)
    {
        return $this->page($request, 'Server', SystemMonitor::forServer($request->boolean('fresh')));
    }

    public function database(Request $request)
    {
        $can = (bool) $request->user()?->canManageMaintenance();

        return $this->page($request, 'Database', SystemMonitor::forDatabase($request->boolean('fresh')), [
            'canMigrate' => $can,
            'migrateState' => $can ? UiMigrator::state() + ['pending' => count(UiMigrator::pending())] : ['enabled' => false, 'until' => null, 'pending' => 0],
        ]);
    }

    public function cron(Request $request)
    {
        return $this->page($request, 'Cron', SystemMonitor::forCron());
    }

    public function security(Request $request)
    {
        $can = (bool) $request->user()?->canManageMaintenance();

        return $this->page($request, 'Security', ['generated_at' => now()->format('Y-m-d H:i:s')], [
            'canManage' => $can,
            'standalone' => $request->is('settings/security'), // opened from the Security menu: no System Monitor tabs
            'pageTitle' => $request->is('settings/security') ? 'Security' : 'System Monitor',
            'security' => $can ? SecurityScanController::payload() : ['last' => null, 'running' => null, 'baseline' => ['state' => 'none'], 'ignored' => [], 'can_accept' => false],
        ]);
    }

    private function page(Request $request, string $name, array $monitor, array $extra = [])
    {
        $this->authorizeSuper($request);

        $monitor['security_alerts'] = SecurityStore::alertCount(); // red badge on the Security tab, banner on every tab

        // Tell monitor:broadcast somebody is watching (each page load / auto reload renews it).
        Cache::put(MonitorBroadcast::WATCH_KEY, 1, 330);

        // CPU / memory are fetched by the page after it renders (reading them can take seconds on some hosts).
        return Inertia::render("Settings::SystemMonitor/{$name}", $extra + [
            'pageTitle' => 'System Monitor',
            'monitor' => $monitor,
            // Managed in Settings > General (super admin, global), same idea as the dashboard refresh.
            'autoRefresh' => AppSetting::get('system_monitor_auto_refresh') !== '0',
            'refreshSeconds' => max(1, min(300, (int) AppSetting::get('system_monitor_refresh_seconds') ?: 10)),
        ]);
    }

    /** Light JSON endpoint polled by the page (CPU / memory only). */
    public function live(Request $request)
    {
        $this->authorizeSuper($request);

        return response()->json(SystemMonitor::live())->header('Cache-Control', 'no-store');
    }

    /** Live MySQL process list, polled while the Database tab is open. */
    public function processes(Request $request)
    {
        $this->authorizeSuper($request);

        return response()->json(SystemMonitor::processes())->header('Cache-Control', 'no-store');
    }

    private function authorizeSuper(Request $request): void
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
    }
}
