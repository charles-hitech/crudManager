<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Middleware\RequireMasterPin;
use App\Support\ReverbProcess;
use App\Support\ReverbSettings;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Company\Models\Company;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\SchemaAudit;

/**
 * Settings > General > Live updates: Reverb connection + start/stop. System super admin only.
 * Start / stop / restart also need the master password. Every action (and every refused attempt) is written to the Activity Log, category "reverb", with user and IP.
 * The secret is never written to the log.
 */
class ReverbSettingsController extends Controller
{
    private const CATEGORY = 'reverb';

    /** 403 for anyone but a super admin, and the refused attempt is audited. */
    private function authorizeSuper(Request $request, string $event): void
    {
        if (! $request->user()?->isSuperAdmin()) {
            SchemaAudit::record($request, self::CATEGORY, 'denied', "Socket {$event} refused: not a super admin", ['attempted' => $event], ActivityLogger::WARNING);
            abort(403);
        }
    }

    public function save(Request $request)
    {
        $this->authorizeSuper($request, 'save');

        $data = $request->validate([
            'app_id' => ['nullable', 'string', 'max:100'],
            'app_key' => ['nullable', 'string', 'max:200'],
            'app_secret' => ['nullable', 'string', 'max:300'],
            'host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'port' => ['nullable', 'integer', 'between:1,65535'],
            'scheme' => ['nullable', 'in:http,https'],
            'public_host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'public_port' => ['nullable', 'integer', 'between:1,65535'],
            'public_scheme' => ['nullable', 'in:http,https'],
            'auto_start' => ['nullable', 'boolean'],
        ]);

        if (filled($data['app_key'] ?? null) && (blank($data['app_id'] ?? null) || blank($data['host'] ?? null) || blank($data['port'] ?? null))) {
            return back()->withErrors(['app_key' => 'App ID, host and port are required together with the app key.']);
        }

        $before = ReverbSettings::form();
        ReverbSettings::save($data);
        $after = ReverbSettings::form();

        // What changed, by name; secret only as "changed" (never its value).
        $changed = [];
        foreach (['app_id', 'app_key', 'host', 'port', 'scheme', 'public_host', 'public_port', 'public_scheme', 'auto_start'] as $f) {
            if ((string) ($before[$f] ?? '') !== (string) ($after[$f] ?? '')) {
                $changed[] = $f;
            }
        }
        if (filled($data['app_secret'] ?? null)) {
            $changed[] = 'app_secret';
        }
        SchemaAudit::record($request, self::CATEGORY, 'settings_saved', 'Socket connection settings saved'.($changed ? ' ('.implode(', ', $changed).')' : ' (no change)'), [
            'changed' => implode(', ', $changed),
            'host' => $after['host'], 'port' => $after['port'], 'scheme' => $after['scheme'],
            'public_host' => $after['public_host'], 'public_port' => $after['public_port'], 'public_scheme' => $after['public_scheme'],
            'secret_changed' => filled($data['app_secret'] ?? null),
        ], ActivityLogger::WARNING);

        return back()->with('flash_message', 'Socket settings saved. Restart the socket server if it does not reload by itself.')->with('flash_type', 'success');
    }

    /**
     * Company-wise socket switches (Socket connection card): companies[<id>] = true|false. Super admin only.
     * Stored per company under app_settings key reverb_enabled (on unless '0'); only the changes are audited.
     */
    public function companies(Request $request)
    {
        $this->authorizeSuper($request, 'company switch');

        // Switching companies on or off changes who gets live updates: needs the master password, like start / stop.
        if ($denied = RequireMasterPin::verify($request)) {
            SchemaAudit::record($request, self::CATEGORY, 'pin_failed', 'Company socket switches not saved: master password missing or wrong', [], ActivityLogger::WARNING);

            return $denied;
        }

        $data = $request->validate([
            'companies' => ['required', 'array'],
            'companies.*' => ['boolean'],
        ]);
        $known = Company::query()->pluck('name', 'id');

        $changed = [];
        foreach ($data['companies'] as $id => $on) {
            $id = (int) $id;
            if (! $known->has($id)) {
                continue; // ignore ids that are not companies
            }
            $was = AppSetting::companyValue($id, 'reverb_enabled') !== '0';
            $now = filter_var($on, FILTER_VALIDATE_BOOLEAN);
            if ($was !== $now) {
                AppSetting::setForCompany($id, 'reverb_enabled', $now ? '1' : '0');
                $changed[$known[$id]] = $now ? 'on' : 'off';
            }
        }

        if ($changed) {
            $text = collect($changed)->map(fn ($v, $name) => "{$name}: {$v}")->implode(', ');
            SchemaAudit::record($request, self::CATEGORY, 'company_switch', 'Socket switched per company ('.$text.')', ['changed' => $text], ActivityLogger::WARNING);
        }

        return back()->with('flash_message', $changed ? 'Socket settings saved for '.count($changed).' company(ies).' : 'No change.')->with('flash_type', 'success');
    }

    /** action = start | stop | restart. Super admin + master PIN. Always answers JSON {ok, message}. */
    public function control(Request $request, string $action)
    {
        $this->authorizeSuper($request, $action);
        abort_unless(in_array($action, ['start', 'stop', 'restart'], true), 404);

        // Master password (4 digit PIN from My Profile). A wrong or missing one is rate limited and logged by the middleware.
        if ($denied = RequireMasterPin::verify($request)) {
            SchemaAudit::record($request, self::CATEGORY, 'pin_failed', "Socket server {$action} not done: master password missing or wrong", ['attempted' => $action], ActivityLogger::WARNING);

            return $denied;
        }
        set_time_limit(90);

        $result = ReverbProcess::{$action}();

        SchemaAudit::record(
            $request, self::CATEGORY, "server_{$action}",
            'Socket server '.$action.($result['ok'] ? ' succeeded' : ' failed').': '.$result['message'],
            ['action' => $action, 'ok' => $result['ok'], 'result' => $result['message']],
            $result['ok'] ? ActivityLogger::WARNING : ActivityLogger::ERROR,
        );

        return response()->json($result + ['can_spawn' => ReverbProcess::canSpawn()]);
    }

    /** Is the socket server up? Silent (not audited) so the page can ask whenever it opens. */
    public function status(Request $request)
    {
        $this->authorizeSuper($request, 'status');

        return response()->json(ReverbSettings::test());
    }

    /** The Test connection button: same check, but audited. */
    public function test(Request $request)
    {
        $this->authorizeSuper($request, 'test');

        $result = ReverbSettings::test();
        SchemaAudit::record($request, self::CATEGORY, 'connection_test', 'Socket connection test: '.($result['ok'] ? 'running' : 'not reachable'), ['ok' => $result['ok']], ActivityLogger::INFO);

        return response()->json($result);
    }
}
