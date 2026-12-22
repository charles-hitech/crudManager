<?php

namespace Modules\ModeManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireMasterPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Modules\Core\Models\Mode;
use Modules\Core\Services\ActivityLogger;
use Modules\Core\Services\ModeManager;
use Modules\Core\Support\CompanyDB;
use Modules\Core\Tenancy\TenantManager;

/**
 * Ports mode-switch.php / mode-switch-action.php / mode-reset.php. Two
 * hardening deviations from legacy, both agreed under the "fix safe
 * issues" policy: (1) the mode-reset delete loop runs inside a DB
 * transaction (legacy looped per-table with no rollback on partial
 * failure); (2) flash messages use the same flash_message/flash_type
 * session keys as every other page (legacy had a second, parallel
 * $_SESSION['flash'] convention used only by this page) — purely
 * internal plumbing, not a business-logic change.
 */
class ModeManagementController extends Controller
{
    /**
     * Mode-scoped tables cleared by a reset (only those that exist and have a `mode` column are touched).
     * settings, users, and modes itself are deliberately NOT in this list: they are preserved across a reset.
     */
    private const RESETTABLE_TABLES = [
        'api_payloads',
    ];

    public function index(ModeManager $modeManager)
    {
        return Inertia::render('ModeManagement::Index', [
            'pageTitle' => 'Mode Management',
            'modes' => collect($modeManager->getModes())->map(fn ($m) => [
                'name' => $m->name,
                'label' => $m->label,
                'is_active' => (bool) $m->is_active,
                'cron_enabled' => (bool) $m->cron_enabled,
            ])->values()->all(),
            'activeMode' => $modeManager->getActiveMode(),
            // Reset Demo Data is for super admins only; company admins may switch modes and toggle cron.
            'canReset' => (bool) auth()->user()?->isSuperAdmin(),
        ]);
    }

    public function switchMode(Request $request, ModeManager $modeManager)
    {
        $modeName = trim((string) $request->input('mode_name'));

        if ($modeName === '') {
            return redirect('/mode')->with('flash_message', 'Invalid mode name.')->with('flash_type', 'danger');
        }

        // Going Live (real data) needs the user's master password.
        if ($modeName === 'live' && ($denied = RequireMasterPin::verify($request))) {
            return $denied;
        }

        if ($modeManager->switchMode($modeName)) {
            return redirect('/mode')->with('flash_message', 'Switched to '.ucfirst($modeName).' mode.')->with('flash_type', 'success');
        }

        return redirect('/mode')->with('flash_message', 'Failed to switch mode. Mode not found.')->with('flash_type', 'danger');
    }

    public function toggleCron(Request $request)
    {
        $modeName = trim((string) $request->input('mode_name'));

        if ($modeName === '') {
            return redirect('/mode')->with('flash_message', 'Invalid mode name.')->with('flash_type', 'danger');
        }

        $mode = Mode::where('name', $modeName)->first();
        if (! $mode) {
            return redirect('/mode')->with('flash_message', 'Invalid mode name.')->with('flash_type', 'danger');
        }

        // Turning cron on/off decides whether scheduled jobs run by themselves, so the user must confirm with the master password.
        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }

        $mode->cron_enabled = ! $mode->cron_enabled;
        $mode->save();

        $label = ucfirst($modeName).' mode';
        $state = $mode->cron_enabled ? 'enabled' : 'disabled';

        return redirect('/mode')->with('flash_message', "Cron {$state} for {$label}.")->with('flash_type', 'success');
    }

    public function reset(Request $request)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $targetMode = trim((string) $request->input('mode_name'));
        $confirm = (string) $request->input('confirm');

        if ($targetMode === 'live') {
            return redirect('/mode')->with('flash_message', 'Reset is not allowed for Live mode.')->with('flash_type', 'danger');
        }

        if ($confirm !== 'RESET') {
            return redirect('/mode')->with('flash_message', 'Reset cancelled — confirmation text did not match.')->with('flash_type', 'warning');
        }

        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }

        if (! Mode::where('name', $targetMode)->exists()) {
            return redirect('/mode')->with('flash_message', "Unknown mode: {$targetMode}")->with('flash_type', 'danger');
        }

        $deleted = [];

        try {
            TenantManager::connection()->transaction(function () use ($targetMode, &$deleted) {
                $schema = TenantManager::schema();
                foreach (self::RESETTABLE_TABLES as $table) {
                    if (! $schema->hasTable($table) || ! $schema->hasColumn($table, 'mode')) {
                        continue;
                    }
                    $count = CompanyDB::table($table, true)->where('mode', $targetMode)->count();
                    if ($count > 0) {
                        CompanyDB::table($table, true)->where('mode', $targetMode)->delete();
                        $deleted[] = "{$table} ({$count} rows)";
                    }
                }
            });
        } catch (\Throwable $e) {
            // Atomic: any failure rolls back the whole reset, unlike the legacy
            // per-table try/catch that could leave a partially-reset mode.
            app(ActivityLogger::class)->error("Mode data reset failed and was rolled back: {$targetMode}: {$e->getMessage()}", 'system');

            return redirect('/mode')->with('flash_message', "Reset failed and was rolled back: {$e->getMessage()}")->with('flash_type', 'danger');
        }

        $summary = empty($deleted)
            ? ucfirst($targetMode).' mode data was already empty — nothing to reset.'
            : ucfirst($targetMode).' mode data reset successfully. Cleared: '.implode(', ', $deleted).'.';

        app(ActivityLogger::class)->info("Mode data reset: {$targetMode}. ".implode(', ', $deleted), 'system');

        return redirect('/mode')->with('flash_message', $summary)->with('flash_type', 'success');
    }
}
