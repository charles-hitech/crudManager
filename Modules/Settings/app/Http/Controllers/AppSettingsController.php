<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\BrandImage;
use App\Support\CronAlerts;
use App\Support\CronJobs;
use App\Support\RequestLimits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Modules\Company\Models\Company;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Services\ActivityLogger;
use Modules\Core\Services\ModeManager;
use Modules\Core\Tenancy\TenantManager;
use Modules\Settings\Models\AppSetting;

/** General Setting (app name, logo, version) and Email Setting (SMTP) tabs. */
class AppSettingsController extends Controller
{
    public function general(Request $request, ModeManager $modeManager)
    {
        return app(SettingsController::class)->index($request, $modeManager, 'general');
    }

    /** Props for the General + Email tabs (never includes the SMTP password). */
    public static function props(): array
    {
        return [
            'general' => self::generalProps(),
            // Super admin only: the global defaults of name/logo/dashboard refresh, for the "Global default" scope.
            'generalGlobal' => auth()->user()?->isSuperAdmin() ? self::generalFields(AppSetting::globalValues(array_merge(AppSetting::BRANDING_KEYS, AppSetting::DASHBOARD_KEYS))) : null,
            'email' => self::emailProps(),
            // Super admin only: the global default SMTP group (no password), for the "Global default" scope.
            'emailGlobal' => auth()->user()?->isSuperAdmin() ? self::mailFields(AppSetting::globalMailValues()) + ['has_password' => AppSetting::hasOwnMailPassword(true)] : null,
            // Server defaults (.env / config/mail.php) — used to prefill the form and by "Use default".
            'mailDefaults' => [
                'mailer' => config('mail.default'),
                'mail_host' => (string) config('mail.mailers.smtp.host'),
                'mail_port' => (string) config('mail.mailers.smtp.port'),
                'mail_encryption' => config('mail.mailers.smtp.scheme') === 'smtps' ? 'ssl' : 'tls',
                'mail_username' => (string) config('mail.mailers.smtp.username'),
                'mail_from_address' => (string) config('mail.from.address'),
                'mail_from_name' => (string) config('mail.from.name'),
            ],
        ];
    }

    /** @param array<string, ?string> $v  name, logo and dashboard-refresh values of ONE scope (blank = not set) */
    private static function generalFields(array $v): array
    {
        return [
            'app_name' => (string) ($v['app_name'] ?? ''),
            'logo_url' => BrandImage::url($v['app_logo'] ?? null),
            'dashboard_auto_refresh' => ($v['dashboard_auto_refresh'] ?? '1') === '1',
            'dashboard_refresh_seconds' => (string) max(5, min(300, (int) (($v['dashboard_refresh_seconds'] ?? '') ?: 10))),
        ];
    }

    /**
     * General tab props. Form values are this company's own name, plus the EFFECTIVE logo/refresh so the page starts from
     * what is live. Version and developer emails exist only for super admins (they are not even sent to others).
     */
    private static function generalProps(): array
    {
        $isSuper = (bool) auth()->user()?->isSuperAdmin();
        $effective = self::generalFields(AppSetting::allValues());
        $ownName = (string) AppSetting::ownValue('app_name', false);

        $props = [
            'app_name' => $ownName,
            'logo_url' => $effective['logo_url'],
            'has_own_logo' => (string) AppSetting::ownValue('app_logo', false) !== '',
            'dashboard_auto_refresh' => $effective['dashboard_auto_refresh'],
            'dashboard_refresh_seconds' => $effective['dashboard_refresh_seconds'],
            // Where each group comes from for this company: company | global | default.
            'sources' => ['branding' => AppSetting::groupSource('branding'), 'dashboard' => AppSetting::groupSource('dashboard')],
            'active_name' => $effective['app_name'],
            // The global default's public branding (shown as the fallback when a company clears its own).
            'global_name' => (string) (AppSetting::globalValues(['app_name'])['app_name'] ?? ''),
            'global_logo_url' => BrandImage::url(AppSetting::globalValues(['app_logo'])['app_logo'] ?? null),
            'can_edit_global' => $isSuper,
            'company_name' => app(CurrentCompany::class)->current()?->name,
        ];

        if ($isSuper) {
            $props += [
                'version_mode' => AppSetting::get('version_mode', 'manual'),
                'app_version' => AppSetting::get('app_version', 'v2.0'),
                'resolved_version' => AppSetting::version(),
                'developer_email' => AppSetting::get('developer_email', ''),
                'system_monitor_auto_refresh' => AppSetting::get('system_monitor_auto_refresh') !== '0',
                'system_monitor_refresh_seconds' => (string) max(1, min(300, (int) AppSetting::get('system_monitor_refresh_seconds') ?: 10)),
                'migrations_auto_off_minutes' => (string) \Modules\Settings\Services\UiMigrator::minutes('migrations'),
                'db_tools_auto_lock_minutes' => (string) \Modules\Settings\Services\UiMigrator::minutes('tools'),
                'voice_agent_enabled' => AppSetting::voiceAgentEnabled(),
                'data_protection_enabled' => AppSetting::dataProtectionEnabled(),
                'require_two_factor' => AppSetting::get('require_two_factor') === '1',
                'allow_master_pin' => AppSetting::ruleOn('allow_master_pin'),
                'allow_two_factor' => AppSetting::ruleOn('allow_two_factor'),
                'allow_ip_restriction' => AppSetting::ruleOn('allow_ip_restriction'),
                // Incoming request limits per minute and IP (4 groups, super admin only).
                'request_limits' => array_values(RequestLimits::all()),
                // Login protection: lock after N wrong sign-ins, block the IP for good after M (global, super admin only).
                'login_protection' => \App\Support\LoginProtection::all() + ['blocked_count' => self::blockedCount()],
                // Multi-tenancy is hidden unless config('tenancy.visible') (TENANCY_VISIBLE=true).
                'tenancy_visible' => (bool) config('tenancy.visible'),
                // Multi-tenancy master switch + companies that currently run on their own database (they block turning it off).
                'multitenancy_enabled' => config('tenancy.visible') ? TenantManager::enabled() : false,
                'tenant_in_use' => config('tenancy.visible') ? self::tenantsInUse() : [],
                // Companies the switch can apply to (ticked = allowed; db_ready ones are locked on).
                'tenancy_companies' => config('tenancy.visible') ? self::tenancyCompanies() : [],
                // Active users with the Developer role: offered as one-click recipients for the cron-failure alerts.
                'developer_users' => User::where('role', User::ROLE_DEVELOPER)->where('is_active', true)
                    ->whereNotNull('email')->where('email', '!=', '')->orderBy('name')->get(['name', 'email'])
                    ->map(fn ($u) => ['name' => $u->name, 'email' => $u->email])->values()->all(),
            ];
        }

        return $props;
    }

    private static function blockedCount(): int
    {
        try {
            return (int) \Illuminate\Support\Facades\DB::table('blocked_ips')->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return list<string> names of companies that currently use their own database */
    private static function tenantsInUse(): array
    {
        try {
            return Company::where('db_ready', true)->orderBy('name')->pluck('name')->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return list<array{id:int,name:string,tenancy_enabled:bool,db_ready:bool}> */
    private static function tenancyCompanies(): array
    {
        try {
            return Company::orderBy('name')->get(['id', 'name', 'tenancy_enabled', 'db_ready'])
                ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'tenancy_enabled' => (bool) $c->tenancy_enabled, 'db_ready' => (bool) $c->db_ready])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string, ?string> $v */
    private static function mailFields(array $v): array
    {
        return [
            'mail_enabled' => ($v['mail_enabled'] ?? '0') === '1',
            'mail_host' => (string) ($v['mail_host'] ?? ''),
            'mail_port' => (string) (($v['mail_port'] ?? '') ?: '587'),
            'mail_encryption' => (string) (($v['mail_encryption'] ?? '') ?: 'tls'),
            'mail_username' => (string) ($v['mail_username'] ?? ''),
            'mail_from_address' => (string) ($v['mail_from_address'] ?? ''),
            'mail_from_name' => (string) ($v['mail_from_name'] ?? ''),
        ];
    }

    /**
     * The Email tab's form values are this company's OWN SMTP group (blank when it has none, so the form starts from the
     * server defaults). What is live right now is `active`; the global default's details are only sent to super admins.
     */
    private static function emailProps(): array
    {
        $source = AppSetting::mailSource();
        $isSuper = (bool) auth()->user()?->isSuperAdmin();
        $effective = self::mailFields(AppSetting::allValues());

        return ($source === 'company' ? $effective : self::mailFields([])) + [
            'has_password' => $source === 'company' && AppSetting::hasOwnMailPassword(false),
            'source' => $source, // company | global | env
            'can_edit_global' => $isSuper,
            'company_name' => app(CurrentCompany::class)->current()?->name,
            'active' => ($source === 'company' || $isSuper) ? $effective : null,
            'global_in_use' => $source === 'global' && $effective['mail_enabled'],
        ];
    }

    /** Bell message to the users of this company who still have to set up two-factor (only when the switch was just turned on). */
    private function notifyTwoFactorRequired(bool $justTurnedOn): void
    {
        if (! $justTurnedOn) {
            return;
        }
        try {
            $companyId = app(CurrentCompany::class)->id();
            $ids = User::query()->where('is_active', true)->whereNull('two_factor_confirmed_at')
                ->where(fn ($q) => $q->whereNull('two_factor_policy')->orWhere('two_factor_policy', 'default'))
                ->when($companyId > 0, fn ($q) => $q->whereHas('companies', fn ($c) => $c->where('companies.id', $companyId)))
                ->pluck('id');
            \Modules\Settings\Models\AppNotification::addFor($ids, '2fa_required', 'Two-factor is now required', 'Your company requires two-factor sign-in. Set it up in Profile > Security.', '/profile#security');
        } catch (\Throwable) {
            // never block saving the settings
        }
    }

    public function saveGeneral(Request $request, ModeManager $modeManager)
    {
        // "company" = this company's own name/logo/dashboard refresh (anyone with the menu); "global" = default for all
        // companies (super admin only). Version and developer emails are always global and super-admin only.
        $global = $request->input('scope') === 'global';
        $isSuper = (bool) $request->user()?->isSuperAdmin();
        abort_if($global && ! $isSuper, 403, 'Only super admins can change the global default.');

        $data = $request->validate([
            'app_name' => ['nullable', 'string', 'max:80'],
            'version_mode' => ['sometimes', Rule::in(['manual', 'auto'])],
            'app_version' => ['nullable', 'string', 'max:40'],
            'logo' => BrandImage::rules(),
            'remove_logo' => ['nullable', 'boolean'],
            'dashboard_auto_refresh' => ['nullable', 'boolean'],
            'dashboard_refresh_seconds' => ['nullable', 'integer'],
            'multitenancy_enabled' => ['sometimes', 'boolean'],
            'system_monitor_auto_refresh' => ['sometimes', 'boolean'],
            'system_monitor_refresh_seconds' => ['sometimes', 'nullable', 'integer'],
            'migrations_auto_off_minutes' => ['sometimes', 'nullable', 'integer'],
            'db_tools_auto_lock_minutes' => ['sometimes', 'nullable', 'integer'],
            'voice_agent_enabled' => ['sometimes', 'boolean'],
            'data_protection_enabled' => ['sometimes', 'boolean'],
            'require_two_factor' => ['sometimes', 'boolean'],
            'allow_master_pin' => ['sometimes', 'boolean'],
            'allow_two_factor' => ['sometimes', 'boolean'],
            'allow_ip_restriction' => ['sometimes', 'boolean'],
            'rl_login' => ['sometimes', 'nullable', 'integer', 'min:'.RequestLimits::MIN, 'max:'.RequestLimits::MAX],
            'rl_sensitive' => ['sometimes', 'nullable', 'integer', 'min:'.RequestLimits::MIN, 'max:'.RequestLimits::MAX],
            'rl_monitor' => ['sometimes', 'nullable', 'integer', 'min:'.RequestLimits::MIN, 'max:'.RequestLimits::MAX],
            'rl_general' => ['sometimes', 'nullable', 'integer', 'min:'.RequestLimits::MIN, 'max:'.RequestLimits::MAX],
            'login_lock_after' => ['sometimes', 'nullable', 'integer', 'min:'.\App\Support\LoginProtection::LOCK_MIN, 'max:'.\App\Support\LoginProtection::LOCK_MAX],
            'login_block_after' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.\App\Support\LoginProtection::BLOCK_MAX],
            'login_block_private' => ['sometimes', 'boolean'],
            'tenancy_company_ids' => ['sometimes', 'array'],
            'tenancy_company_ids.*' => ['integer', Rule::exists('companies', 'id')->whereNull('deleted_at')],
            'developer_email' => ['nullable', 'string', 'max:1000', function ($attr, $value, $fail) {
                foreach (CronAlerts::recipients((string) $value) as $e) {
                    if (! filter_var($e, FILTER_VALIDATE_EMAIL)) {
                        $fail("\"{$e}\" is not a valid email address.");
                    }
                }
            }],
        ]);

        $values = ['app_name' => trim($data['app_name'] ?? '')];

        // Global and super-admin only: anything a company admin posts for these is ignored.
        if ($isSuper) {
            // While the feature is hidden the switch and the company list are never changed from here.
            if (! config('tenancy.visible')) {
                unset($data['multitenancy_enabled'], $data['tenancy_company_ids']);
            }
            if (array_key_exists('multitenancy_enabled', $data)) {
                $on = $request->boolean('multitenancy_enabled');
                // OFF is refused while a company still reads/writes its own database (its data would seem to vanish).
                if (! $on && ($inUse = self::tenantsInUse())) {
                    return back()->with('flash_message', 'Cannot turn multi-tenancy off: '.implode(', ', $inUse).' still use their own database. Open Companies > Edit and click "Back to shared database" first.')->with('flash_type', 'danger');
                }
                $values['multitenancy_enabled'] = $on ? '1' : '0';
            }
            // Which companies it applies to. Companies already on their own database always stay allowed.
            if (config('tenancy.visible') && $request->boolean('multitenancy_enabled') && array_key_exists('tenancy_company_ids', $data)) {
                $ids = collect($data['tenancy_company_ids'])->map(fn ($i) => (int) $i)->unique()->all();
                Company::query()->update(['tenancy_enabled' => false]);
                Company::query()->where(fn ($q) => $q->whereIn('id', $ids)->orWhere('db_ready', true))->update(['tenancy_enabled' => true]);
            }
            if (array_key_exists('system_monitor_refresh_seconds', $data)) {
                $values['system_monitor_auto_refresh'] = $request->boolean('system_monitor_auto_refresh') ? '1' : '0';
                $values['system_monitor_refresh_seconds'] = (string) max(1, min(300, (int) ($data['system_monitor_refresh_seconds'] ?? 10) ?: 10));
            }
            foreach (['migrations_auto_off_minutes', 'db_tools_auto_lock_minutes'] as $minKey) {
                if (array_key_exists($minKey, $data)) {
                    $values[$minKey] = (string) max(1, min(120, (int) ($data[$minKey] ?? 10) ?: 10));
                }
            }
            // Request limits: blank = back to the built-in default (stored empty, read as default).
            foreach (RequestLimits::keys() as $rlKey) {
                if (array_key_exists($rlKey, $data)) {
                    $values[$rlKey] = $data[$rlKey] === null || $data[$rlKey] === '' ? '' : (string) $data[$rlKey];
                }
            }
            // Login protection (global). The block number must be higher than the lock number (0 = never block).
            if ($request->has('login_lock_after') || $request->has('login_block_after')) {
                $lockAfter = (int) ($data['login_lock_after'] ?? '') ?: \App\Support\LoginProtection::LOCK_DEFAULT;
                $blockAfter = array_key_exists('login_block_after', $data) && $data['login_block_after'] !== null ? (int) $data['login_block_after'] : \App\Support\LoginProtection::BLOCK_DEFAULT;
                if ($blockAfter > 0 && $blockAfter <= $lockAfter) {
                    return back()->withErrors(['login_block_after' => 'Must be higher than the lock number ('.$lockAfter.'), or 0 to never block.']);
                }
                $values['login_lock_after'] = (string) $lockAfter;
                $values['login_block_after'] = (string) $blockAfter;
            }
            if ($request->has('login_block_private')) {
                $values['login_block_private'] = $request->boolean('login_block_private') ? '1' : '0';
            }
            if ($request->has('data_protection_enabled')) {
                $values['data_protection_enabled'] = $request->boolean('data_protection_enabled') ? '1' : '0';
            }
            if (! $global) { // user security rules: per company, never a global default
                foreach (['allow_master_pin', 'allow_two_factor', 'allow_ip_restriction'] as $rule) {
                    if ($request->has($rule)) {
                        $values[$rule] = $request->boolean($rule) ? '1' : '0';
                    }
                }
            }
            if (! $global && $request->has('require_two_factor')) {
                $values['require_two_factor'] = $request->boolean('require_two_factor') ? '1' : '0';
                $this->notifyTwoFactorRequired($request->boolean('require_two_factor') && AppSetting::get('require_two_factor') !== '1');
            }
            if ($request->has('voice_agent_enabled')) {
                $values['voice_agent_enabled'] = $request->boolean('voice_agent_enabled') ? '1' : '0';
            }
            $values['developer_email'] = implode(', ', CronAlerts::recipients((string) ($data['developer_email'] ?? '')));
            if (isset($data['version_mode'])) {
                $values['version_mode'] = $data['version_mode'];
                $values['app_version'] = trim($data['app_version'] ?? '') ?: 'v2.0';
            }
        }

        try {
            // Delete the old file only when it belongs to THIS scope: a company must never delete the global logo it merely inherits.
            $old = AppSetting::ownValue('app_logo', $global);
            if ($request->hasFile('logo')) {
                $values['app_logo'] = BrandImage::store($request->file('logo'));
                BrandImage::delete($old);
            } elseif ($request->boolean('remove_logo')) {
                $values['app_logo'] = ''; // company scope: falls back to the global logo; global scope: built-in logo
                BrandImage::delete($old);
            }

            // Dashboard auto-refresh is a group. A company only gets its own once it actually changes it (or already has one).
            $refresh = $request->boolean('dashboard_auto_refresh') ? '1' : '0';
            $seconds = (string) max(5, min(300, (int) ($data['dashboard_refresh_seconds'] ?? 10)));
            $live = AppSetting::allValues();
            $changed = $refresh !== (($live['dashboard_auto_refresh'] ?? '1') === '1' ? '1' : '0') || $seconds !== (string) max(5, min(300, (int) (($live['dashboard_refresh_seconds'] ?? '') ?: 10)));
            if ($global || $changed || AppSetting::groupSource('dashboard') === 'company') {
                $values['dashboard_auto_refresh'] = $refresh;
                $values['dashboard_refresh_seconds'] = $seconds;
            }

            AppSetting::setMany($values, $global);
            Cache::forget('app_settings.auto_version');
            TenantManager::forgetEnabled();
        } catch (\Throwable $e) {
            app(ActivityLogger::class)->error('General settings save failed: '.$e->getMessage(), 'settings');

            return back()->with('flash_message', 'Could not save: '.$e->getMessage())->with('flash_type', 'danger');
        }

        return back()->with('flash_message', $global ? 'Global default saved.' : 'General settings saved for this company.')->with('flash_type', 'success');
    }

    /** Drop this company's own name/logo and/or dashboard refresh so the global default applies again. */
    public function resetGeneral(Request $request)
    {
        $data = $request->validate(['groups' => ['required', 'array'], 'groups.*' => ['in:branding,dashboard']]);
        $keys = [];
        foreach ($data['groups'] as $g) {
            $keys = array_merge($keys, AppSetting::groupKeys($g));
        }

        // The company's own logo file goes with its setting (never the global one).
        if (in_array('app_logo', $keys, true)) {
            BrandImage::delete(AppSetting::ownValue('app_logo', false));
        }
        AppSetting::clearCompany($keys);

        return back()->with('flash_message', 'This company now uses the global default.')->with('flash_type', 'success');
    }

    public function saveEmail(Request $request)
    {
        // "company" = this company's own SMTP (anyone with the menu); "global" = default for all companies (super admin only).
        $global = $request->input('scope') === 'global';
        abort_if($global && ! $request->user()?->isSuperAdmin(), 403, 'Only super admins can change the global default.');

        $data = $request->validate([
            'mail_enabled' => ['nullable', 'boolean'],
            'mail_host' => ['nullable', 'required_if:mail_enabled,1', 'string', 'max:190'],
            'mail_port' => ['nullable', 'integer', 'between:1,65535'],
            'mail_encryption' => ['required', Rule::in(['tls', 'ssl', 'none'])],
            'mail_username' => ['nullable', 'string', 'max:190'],
            'mail_password' => ['nullable', 'string', 'max:255'],
            'mail_from_address' => ['nullable', 'required_if:mail_enabled,1', 'email', 'max:190'],
            'mail_from_name' => ['nullable', 'string', 'max:100'],
        ]);

        $values = [
            'mail_enabled' => $request->boolean('mail_enabled') ? '1' : '0',
            'mail_host' => trim($data['mail_host'] ?? ''),
            'mail_port' => (string) ($data['mail_port'] ?? 587),
            'mail_encryption' => $data['mail_encryption'],
            'mail_username' => trim($data['mail_username'] ?? ''),
            'mail_from_address' => trim($data['mail_from_address'] ?? ''),
            'mail_from_name' => trim($data['mail_from_name'] ?? ''),
        ];
        // Blank password keeps the stored one.
        if (! empty($data['mail_password'])) {
            $values['mail_password'] = AppSetting::encrypt($data['mail_password']);
        }

        AppSetting::setMany($values, $global);

        return back()->with('flash_message', $global ? 'Global default email settings saved.' : 'Email settings saved for this company.')->with('flash_type', 'success');
    }

    /** Drop this company's own SMTP so the global default (or the server .env) applies again. */
    public function resetEmail()
    {
        AppSetting::clearCompanyMail();

        return back()->with('flash_message', 'This company now uses the global default email settings.')->with('flash_type', 'success');
    }

    /** Sends a sample cron-failure alert to the developer emails typed in the form, using the SAVED Email Setting. */
    public function testAlert(Request $request)
    {
        $request->validate(['emails' => ['nullable', 'string', 'max:1000']]);
        foreach (CronAlerts::recipients((string) $request->input('emails')) as $e) {
            if (! filter_var($e, FILTER_VALIDATE_EMAIL)) {
                return response()->json(['success' => false, 'message' => "\"{$e}\" is not a valid email address."]);
            }
        }
        // Developer users' emails are always included (automatic), plus the extra addresses typed in the form.
        $to = CronAlerts::developerRecipients((string) $request->input('emails'));
        if ($to === []) {
            return response()->json(['success' => false, 'message' => 'No recipients: add a developer user with an email or type an address.']);
        }
        if (AppSetting::get('mail_enabled', '0') !== '1' || AppSetting::get('mail_host', '') === '') {
            return response()->json(['success' => false, 'message' => 'Email Setting is not enabled or saved yet. Configure and save it first (right side), then test again.']);
        }

        $appName = AppSetting::get('app_name') ?: config('app.name');
        try {
            CronAlerts::send($to, "[{$appName}] TEST: cron job failing alert", "This is a TEST of the developer alert.\n\nWhen a cron job fails more than ".CronJobs::ALERT_AFTER." times in a row, an email like this is sent with the job name, error count and last error.\n\nJob: Sample job (Erply pull)\nError count: 4\nLast error:\nHTTP 500 from https://example.com/cron\n\nDetails: ".rtrim((string) config('app.url'), '/')."/workflow?errors=1\n");
        } catch (\Throwable $e) {
            app(ActivityLogger::class)->warning('Developer alert test failed: '.$e->getMessage(), 'settings');

            return response()->json(['success' => false, 'message' => 'Send failed: '.$e->getMessage()]);
        }

        return response()->json(['success' => true, 'message' => 'Test alert sent to '.implode(', ', $to).'. Check the inbox (and Spam).']);
    }

    /** Sends a real message through the SMTP details currently typed in the form (saved or not). */
    public function testEmail(Request $request)
    {
        $data = $request->validate([
            'to' => ['required', 'email'],
            'mail_host' => ['required', 'string', 'max:190'],
            'mail_port' => ['required', 'integer', 'between:1,65535'],
            'mail_encryption' => ['required', Rule::in(['tls', 'ssl', 'none'])],
            'mail_username' => ['nullable', 'string'],
            'mail_password' => ['nullable', 'string'],
            'mail_from_address' => ['required', 'email'],
            'mail_from_name' => ['nullable', 'string', 'max:100'],
        ]);

        // Blank password = the one stored for the scope being edited only: never the global one for a company admin.
        $global = $request->input('scope') === 'global';
        abort_if($global && ! $request->user()?->isSuperAdmin(), 403, 'Only super admins can test the global default.');
        $data['mail_password'] = ($data['mail_password'] ?? '') !== '' ? $data['mail_password'] : AppSetting::ownMailPassword($global);
        $appName = AppSetting::get('app_name') ?: config('app.name');

        // Servers on port 587/465 almost always need a login. Catch the obvious mistake before connecting.
        $user = trim((string) ($data['mail_username'] ?? ''));
        if ($user !== '' && empty($data['mail_password'])) {
            return response()->json(['success' => false, 'message' => 'Password is empty. Type the password for "'.$user.'" (it is only remembered after you press Save changes).']);
        }
        if ($user === '' && ! in_array((int) $data['mail_port'], [25, 1025, 2525], true) && ! in_array($data['mail_host'], ['127.0.0.1', 'localhost'], true)) {
            return response()->json(['success' => false, 'message' => 'Username is empty. This server needs a login — enter the full mailbox address (e.g. alert@yourdomain.com) as Username and its password.']);
        }
        $data['mail_username'] = $user;

        try {
            Mail::build(AppSetting::smtpConfig($data))->raw(
                "This is a test email from {$appName}.\n\nIf you can read this, your SMTP settings work.",
                function ($m) use ($data, $appName) {
                    $m->to($data['to'])
                        ->from($data['mail_from_address'], ($data['mail_from_name'] ?? '') ?: $appName)
                        ->subject("[{$appName}] SMTP test email");
                }
            );
        } catch (\Throwable $e) {
            app(ActivityLogger::class)->warning('SMTP test failed: '.$e->getMessage(), 'settings');

            $msg = $e->getMessage();
            if (stripos($msg, 'AUTH') !== false || str_contains($msg, '535') || str_contains($msg, '530')) {
                $msg .= ' — Check Username (use the full mailbox address) and Password, and that Encryption matches the port (587 = TLS, 465 = SSL).';
            }

            return response()->json(['success' => false, 'message' => 'Send failed: '.$msg]);
        }

        return response()->json(['success' => true, 'message' => "The SMTP server {$data['mail_host']}:{$data['mail_port']} accepted the message for {$data['to']} (from {$data['mail_from_address']}). If it is not in the inbox, check Spam/Promotions, or the provider's sent/activity log."]);
    }
}
