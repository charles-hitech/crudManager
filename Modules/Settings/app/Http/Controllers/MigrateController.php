<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireMasterPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Modules\Settings\Services\SchemaAudit;
use Modules\Settings\Services\UiMigrator;

/**
 * Run `php artisan migrate` from the System Monitor > Database tab.
 * System super admin only. Locked by default: the admin unlocks it (master password) from Migrations & schema and it
 * locks itself again after the minutes set in Settings > General (two locks: Migrations and Database tools). The password is typed again on every run.
 */
class MigrateController extends Controller
{
    /** Pending files + dry-run SQL for the confirm dialog (read-only, no password needed). */
    public function pending(Request $request)
    {
        $this->authorizeMigrate($request);

        $pending = UiMigrator::pending();

        return response()->json([
            'database' => (string) config('database.connections.'.config('database.default').'.database'),
            'env' => (string) config('app.env'),
            'pending' => $pending,
            'destructive' => collect($pending)->contains('destructive', true),
            'sql' => $pending ? UiMigrator::dryRun() : '',
        ])->header('Cache-Control', 'no-store');
    }

    public function run(Request $request)
    {
        $this->authorizeMigrate($request);

        $data = $request->validate([
            'backup_confirmed' => ['accepted'],
            'destructive_confirmed' => ['nullable', 'boolean'],
        ], ['backup_confirmed.accepted' => 'Confirm that you have taken a database backup.']);

        // Running migrations needs the master password (a JSON 422 with errors.master_password for this fetch call).
        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }

        $pending = UiMigrator::pending();
        if (! $pending) {
            return response()->json(['ok' => true, 'output' => 'Nothing to migrate.', 'ran' => []]);
        }
        $names = array_column($pending, 'name');
        $destructive = collect($pending)->contains('destructive', true);
        if ($destructive && ! ($data['destructive_confirmed'] ?? false)) {
            SchemaAudit::record($request, SchemaAudit::MIGRATION, 'run_denied', 'Migration run refused: destructive changes not confirmed ('.implode(', ', $names).')', ['reason' => 'destructive_not_confirmed', 'pending' => $names]);
            throw ValidationException::withMessages(['destructive_confirmed' => 'Confirm that you reviewed the destructive changes.']);
        }

        $lock = Cache::lock('ui-migrate', 600);
        if (! $lock->get()) {
            SchemaAudit::record($request, SchemaAudit::MIGRATION, 'run_denied', 'Migration run refused: another migration is already running', ['reason' => 'locked', 'pending' => $names]);

            return response()->json(['ok' => false, 'output' => 'A migration is already running. Try again in a minute.', 'ran' => []], 409);
        }

        // Written before the run, so an attempt that crashes the request is still on record.
        SchemaAudit::record($request, SchemaAudit::MIGRATION, 'run_started', 'Migration run started: '.implode(', ', $names), [
            'pending' => $names, 'destructive' => $destructive, 'backup_confirmed' => (bool) $data['backup_confirmed'],
            'destructive_confirmed' => (bool) ($data['destructive_confirmed'] ?? false), 'sql' => UiMigrator::dryRun(),
        ]);

        $started = microtime(true);
        try {
            @set_time_limit(0);
            $result = UiMigrator::run();
        } catch (\Throwable $e) {
            SchemaAudit::record($request, SchemaAudit::MIGRATION, 'run_finished', 'Migration run crashed: '.$e->getMessage(), ['ok' => false, 'pending' => $names, 'duration_ms' => (int) ((microtime(true) - $started) * 1000)], 'error');
            throw $e;
        } finally {
            $lock->release();
        }

        SchemaAudit::record($request, SchemaAudit::MIGRATION, 'run_finished',
            'Migration run '.($result['ok'] ? 'finished' : 'FAILED').': '.(implode(', ', $result['ran']) ?: 'nothing ran'),
            ['ok' => $result['ok'], 'ran' => $result['ran'], 'duration_ms' => (int) ((microtime(true) - $started) * 1000), 'output' => $result['output']],
            $result['ok'] ? 'info' : 'error');

        // Done: disarm the button again (also after a failure, a re-run needs the password once more).
        UiMigrator::switchOff();
        \App\Support\Realtime::locks();

        Log::warning('UI migrate run by user #'.$request->user()->id.' ip '.$request->ip().' ('.($result['ok'] ? 'ok' : 'FAILED').'): '.implode(', ', $result['ran']));

        return response()->json($result, $result['ok'] ? 200 : 500);
    }

    /** Unlock (auto-locks after the minutes set in Settings > General) or lock again. Both need the master password. */
    public function toggle(Request $request)
    {
        $this->authorizeSystem($request);

        $on = $request->boolean('on');
        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }
        $on ? UiMigrator::unlock('migrations') : UiMigrator::lock('migrations');
        \App\Support\Realtime::locks();
        Log::warning('UI migrate switch '.($on ? 'ON' : 'OFF').' by user #'.$request->user()->id.' ip '.$request->ip());
        if ($on) {
            \App\Support\PushNotifier::notify('system', null, 'Migrations unlocked', 'Unlocked by '.$request->user()->name.' for '.UiMigrator::onMinutes().' minutes.', '/settings/system-monitor/database');
        }
        SchemaAudit::record($request, SchemaAudit::MIGRATION, $on ? 'switch_on' : 'switch_off', 'Migrations '.($on ? 'unlocked for '.UiMigrator::onMinutes().' minutes' : 'locked'), ['until' => UiMigrator::state()['until']]);

        return response()->json(UiMigrator::state())->header('Cache-Control', 'no-store');
    }

    /**
     * POST {lock: migrations|tools, on}: open or close one of the two locks (both locked by default). Both directions need the
     * master password.
     */
    public function lock(Request $request)
    {
        $this->authorizeSystem($request);
        $d = $request->validate(['lock' => ['required', 'in:'.implode(',', UiMigrator::LOCKS)], 'on' => ['required', 'boolean']]);
        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }
        $on = (bool) $d['on'];
        $on ? UiMigrator::unlock($d['lock']) : UiMigrator::lock($d['lock']);
        $label = ['migrations' => 'Migrations', 'tools' => 'Database tools'][$d['lock']];
        Log::warning("DB lock {$d['lock']} ".($on ? 'UNLOCKED' : 'LOCKED').' by user #'.$request->user()->id.' ip '.$request->ip());
        if ($on) {
            \App\Support\PushNotifier::notify('system', null, "{$label} unlocked", 'Unlocked by '.$request->user()->name.' for '.UiMigrator::minutes($d['lock']).' minutes.', '/settings/system-monitor/database');
        }
        SchemaAudit::record($request, SchemaAudit::MIGRATION, $on ? 'unlocked' : 'locked', "$label ".($on ? 'unlocked for '.UiMigrator::minutes($d['lock']).' minutes' : 'locked'), ['lock' => $d['lock'], 'until' => UiMigrator::state()['locks'][$d['lock']]['until']]);
        \App\Support\Realtime::locks();

        return response()->json(UiMigrator::state())->header('Cache-Control', 'no-store');
    }

    /** Light status poll so the badge and the switch stay live (works while the switch is off too). */
    public function status(Request $request)
    {
        $this->authorizeSystem($request);

        $state = UiMigrator::state();
        // Always counted (file list + one query): the card hides itself while there is nothing to migrate.
        $state['pending'] = count(UiMigrator::pending());

        return response()->json($state)->header('Cache-Control', 'no-store');
    }

    private function authorizeSystem(Request $request): void
    {
        abort_unless($request->user()?->canManageMaintenance(), 403, 'Only a system super admin can run migrations.');
    }

    /** System super admin + the switch must be on: otherwise the route does not exist. */
    private function authorizeMigrate(Request $request): void
    {
        $this->authorizeSystem($request);
        abort_unless(UiMigrator::enabled(), 404);
    }
}
