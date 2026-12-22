<?php

namespace App\Http\Middleware;

use App\Support\BrandImage;
use App\Support\CronJobs;
use App\Support\LoginDevices;
use App\Support\PushSettings;
use App\Support\ReverbSettings;
use App\View\Composers\SidebarComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Middleware;
use Modules\Company\Services\CurrentCompany;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\SensitiveColumnScanner;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'inertia';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Props available to every Inertia page.
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return array_merge(parent::share($request), [
            'auth' => fn () => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'roleLabel' => $user->roleLabel(),
                'username' => $user->username,
                'avatar' => $user->avatar_url,
                'canSettings' => Gate::allows('menu-read', 'settings'),
                'canAccent' => $user->isSuperAdmin(),
                'isSuper' => $user->isSuperAdmin(),
                'canMaintenance' => $user->canManageMaintenance(),
            ] : null,

            // Current CSRF token. Logging in regenerates the session token, so the <meta> tag rendered
            // on the login page goes stale; the client refreshes it from this prop on every navigation.
            'csrf' => fn () => csrf_token(),

            'nav' => fn () => $user ? $this->navigation() : null,

            // Active company plus the companies this user may switch between.
            'company' => fn () => $user ? [
                'current' => app(CurrentCompany::class)->current()?->only(['id', 'name', 'accent']),
                'canSwitch' => $user->canSwitchCompany(),
                'options' => $user->canSwitchCompany()
                    ? app(CurrentCompany::class)->allowed()
                        ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'down' => app(CurrentCompany::class)->isDown($c->id)])->values()
                    : [],
                // Set while the company is down for maintenance (super admins still get in and see a banner).
                'down' => ($d = app(CurrentCompany::class)->downInfo()) ? [
                    'message' => $d['message'],
                    'system' => $d['system'],
                    'since' => $d['since']?->toIso8601String(),
                    'until' => $d['until']?->toIso8601String(),
                ] : null,
            ] : null,

            // Reverb live updates: which channels this page may join. Pages fall back to polling when `enabled` is false
            // (server not configured, or switched off for this company in Settings > General).
            'realtime' => fn () => $user ? [
                'enabled' => AppSetting::realtimeEnabled(),
                'channel' => ($cid = app(CurrentCompany::class)->current()?->id) ? 'company.'.$cid : null,
                // Public connection details for Echo (read at runtime, no npm build needed).
                'client' => ReverbSettings::client(),
                // The signed-in user's own channel: the header bell refreshes the moment a notification is added.
                'userChannel' => AppSetting::realtimeAvailable() ? 'App.Models.User.'.$user->id : null,
                'monitorChannel' => $user->isSuperAdmin() && AppSetting::realtimeAvailable() ? 'system-monitor' : null,
            ] : null,

            // Alert sounds (Settings > Notifications): which tone each level plays, and each event's level. Played by the bell.
            'alertSounds' => fn () => $user ? ['levels' => PushSettings::sounds()['levels'], 'events' => PushSettings::eventLevels(), 'library' => PushSettings::soundUrls()] : null,

            // Company rules for the user form's Security box (Settings > General > User security rules).
            'securityRules' => fn () => $user ? [
                'master_pin' => AppSetting::ruleOn('allow_master_pin'),
                'two_factor' => AppSetting::ruleOn('allow_two_factor'),
                'ip' => AppSetting::ruleOn('allow_ip_restriction'),
            ] : null,

            // "Was this you?" for a sign-in from a new device or network, shown on the user's OTHER devices.
            'loginAlert' => fn () => $user ? LoginDevices::pendingFor($request, $user) : null,

            // Top warning banner for system super admins: sensitive columns still stored as plain text (Settings > General can switch it off).
            'dataProtection' => fn () => ($user?->canManageMaintenance() && AppSetting::dataProtectionEnabled()) ? SensitiveColumnScanner::banner() : null,

            // Header bell: jobs currently failing (only for users who may open the Workflow page).
            'cronErrors' => fn () => ($user && Gate::allows('menu-read', 'workflow')) ? CronJobs::errorSummary() : null,

            // Branding from Settings > General (falls back to the built-in SyncCare look).
            'app' => fn () => [
                'name' => AppSetting::get('app_name') ?: 'SyncCare',
                'logo' => BrandImage::url(AppSetting::get('app_logo')) ?: '/assets/img/synccare-icon-64.png',
                'customName' => (bool) AppSetting::get('app_name'),
                'version' => AppSetting::version(),
                // Inspect / DevTools blocked: the client also removes the framework markers technology-detect tools look for.
                'guard' => ! AppSetting::inspectAllowed(),
            ],

            'flash' => fn () => [
                'message' => $request->session()->get('flash_message'),
                'type' => $request->session()->get('flash_type', 'info'),
                'loginError' => $request->session()->get('login_error'),
                // Seconds the login page must stay locked (set after 5 wrong attempts, see App\Support\LoginThrottle).
                'loginLock' => $request->session()->get('login_lock'),
                // Profile → Security: shown once right after the action (never stored in page props).
                'revealedPin' => $request->session()->get('revealed_pin'),
                'recoveryCodes' => $request->session()->get('recovery_codes'),
            ],
        ]);
    }

    /**
     * Sidebar sections, active mode and which menu keys the user may write to.
     * Reuses the legacy sidebar query (SidebarComposer::build()).
     */
    private function navigation(): array
    {
        [$sections, $mode] = app(SidebarComposer::class)->build();

        $writable = [];
        $out = [];
        foreach ($sections as $name => $items) {
            $out[] = [
                'name' => $name,
                'items' => array_map(function ($item) use (&$writable) {
                    if (Gate::allows('menu-write', $item->menu_key)) {
                        $writable[] = $item->menu_key;
                    }

                    return [
                        'key' => $item->menu_key,
                        'label' => $item->label,
                        'description' => $item->description ?? '',
                        'icon' => $item->icon,
                        'route' => $item->route,
                    ];
                }, $items),
            ];
        }

        return ['sections' => $out, 'mode' => $mode, 'writable' => $writable, 'voice' => AppSetting::voiceAgentEnabled(), 'ai' => (fn ($c) => $c['enabled'] && $c['has_key'])(AppSetting::aiConfig()), 'aiLang' => AppSetting::aiConfig()['language'], 'aiLangs' => AppSetting::aiLanguages(), 'tz' => config('app.timezone')]; // footer Voice agent: Settings -> General switch
    }
}
