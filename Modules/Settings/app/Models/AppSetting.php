<?php

namespace Modules\Settings\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Traits\HasUserstamps;
use Modules\Core\Traits\UsesCentralConnection;

/**
 * Application-wide key/value settings (branding, version, SMTP). Unlike {@see Setting}
 * these are NOT scoped by demo/live mode.
 */
class AppSetting extends Model
{
    use HasUserstamps;
    use SoftDeletes;
    use UsesCentralConnection;

    protected $table = 'app_settings';

    protected $fillable = ['company_id', 'setting_key', 'setting_value'];

    private const CACHE_PREFIX = 'app_settings.all.';

    private const MEMO_TTL = 2.0;

    /** @var array<int, array{0: float, 1: array<string, ?string>}> company id => [loaded at, settings] */
    private static array $memo = [];

    /** Server-wide keys: one shared row (company_id NULL) for every company. */
    public const GLOBAL_KEYS = [
        'app_version', 'version_mode', 'system_down', 'system_down_message', 'system_down_at', 'system_down_until',
        // Developer alert emails: one value for every company (super admin only, never shown to others).
        'developer_email',
        // Settings > Data Protection: JSON {table: [columns]} stored encrypted (App/Support/ColumnCrypt).
        'encrypted_columns',
        // Settings > General: Data Protection monitoring (scan + warning banner) on / off. Encrypted data stays readable either way.
        'data_protection_enabled',
        // Settings > General: browser inspect / DevTools / view-source allowed. On unless '0' (read on the login page too).
        'allow_inspect',
        // Settings > General: days "Keep me signed in on this device" lasts (read on the login page too).
        'remember_days',
        // Master switch for one database per company (super admin only).
        'multitenancy_enabled',
        // System Monitor auto refresh (super admin only).
        'system_monitor_auto_refresh', 'system_monitor_refresh_seconds',
        // Sign-in protection (Login Security > Protection settings): read before anybody is signed in, so one value for every company.
        'login_lock_after', 'login_block_after', 'login_block_local', 'login_unblock_after_hours',
        // "Run migrations" button on System Monitor > Database: on until this time (system super admin switches it on/off).
        'ui_migrate_until', 'migrations_auto_off_minutes', 'db_lock_tools_until', 'db_tools_auto_lock_minutes',
        // System Monitor > Security: badge numbers of the last scan.
        'security_alerts', 'security_last_scan_at', 'security_status', 'security_alert_hash',
        // Database backups (Migrations & schema > Backup): retention and options.
        'backup_keep_count', 'backup_keep_days', 'backup_include_tenants', 'backup_gzip', 'backup_skip_data',
        'backup_remote_enabled', 'backup_remote_driver', 'backup_remote_host', 'backup_remote_port', 'backup_remote_username', 'backup_remote_root', 'backup_remote_ssl', 'backup_remote_passive', 'backup_remote_keep_count', 'backup_remote_keep_days', 'backup_remote_password', 'backup_remote_key',
        // Incoming request limits per minute and IP (super admin only): see App\Support\RequestLimits.
        'rl_login', 'rl_sensitive', 'rl_monitor', 'rl_general',
    ];

    /**
     * Whether the footer voice agent is switched on for the CURRENT company (a per-company key, not global).
     * Set by a super admin in Companies > Edit or Settings > General. On unless explicitly off.
     */
    /** Company rules for the user security box: allow_master_pin | allow_two_factor | allow_ip_restriction. On unless explicitly '0'. */
    public static function ruleOn(string $key): bool
    {
        return static::get($key) !== '0';
    }

    /** Whether browsers may inspect the page (right-click, F12, view source, DevTools). On unless explicitly off. */
    public static function inspectAllowed(): bool
    {
        return static::get('allow_inspect') !== '0';
    }

    /** Days the "Keep me signed in on this device" cookie lasts: 1-365, 30 when unset or invalid. */
    public static function rememberDays(): int
    {
        return max(1, min(365, (int) static::get('remember_days') ?: 30));
    }

    /** Data Protection monitoring (risk scan + banner). On unless explicitly off. */
    public static function dataProtectionEnabled(): bool
    {
        return static::get('data_protection_enabled') !== '0';
    }

    /**
     * Live updates over Reverb for the CURRENT company (per-company key, on unless explicitly off).
     * False when the Reverb server isn't configured at all, so pages fall back to polling.
     */
    public static function realtimeEnabled(): bool
    {
        return static::realtimeAvailable() && static::get('reverb_enabled') !== '0';
    }

    /** Whether broadcasting is wired up on this server (BROADCAST_CONNECTION=reverb and an app key set). */
    public static function realtimeAvailable(): bool
    {
        return config('broadcasting.default') === 'reverb' && filled(config('broadcasting.connections.reverb.key'));
    }

    public static function voiceAgentEnabled(): bool
    {
        return static::get('voice_agent_enabled') !== '0';
    }

    /**
     * The AI assistant of the CURRENT company (all per-company keys, off until a super admin turns it on).
     * `chain` is the ordered list of services to try (priority order) with the keys DECRYPTED: it must never be sent to the browser.
     *
     * @return array{enabled: bool, daily_limit: int, language: string, chain: list<array{provider: string, model: string, key: string, enabled: bool}>, has_key: bool}
     */
    public static function aiConfig(): array
    {
        $chain = [];
        foreach (static::aiStoredChain() as $e) {
            try {
                $key = $e['key_enc'] !== '' ? Crypt::decryptString($e['key_enc']) : '';
            } catch (\Throwable) {
                $key = '';
            }
            $chain[] = ['provider' => $e['provider'], 'model' => $e['model'], 'key' => $key, 'enabled' => $e['enabled']];
        }

        return [
            'enabled' => static::get('ai_enabled') === '1',
            'daily_limit' => max(1, min(5000, (int) static::get('ai_daily_limit', '200'))),
            'language' => \App\Support\Llm\AgentLanguages::pick(static::get('ai_language'), null, static::aiLanguages()),
            'chain' => $chain,
            'has_key' => (bool) array_filter($chain, fn ($e) => $e['enabled'] && $e['key'] !== ''),
        ];
    }

    /** @return array{0: list<string>, 1: list<array<string, string>>} hidden codes and custom languages saved for this company */
    private static function aiLanguageSettings(): array
    {
        $hidden = json_decode((string) static::get('ai_lang_hidden', ''), true);
        $custom = json_decode((string) static::get('ai_lang_custom', ''), true);

        return [is_array($hidden) ? array_values(array_filter($hidden, 'is_string')) : [], is_array($custom) ? $custom : []];
    }

    /** Languages the agent offers to this company (enabled ones only): code => name, native, tag. */
    public static function aiLanguages(): array
    {
        return \App\Support\Llm\AgentLanguages::enabled(...static::aiLanguageSettings());
    }

    /** Every language with `custom` and `enabled` flags, for the AI Assistant settings screen. */
    public static function aiLanguageRows(): array
    {
        return \App\Support\Llm\AgentLanguages::build(...static::aiLanguageSettings());
    }

    /**
     * The saved list with keys still ENCRYPTED. A company that only has the older single service + key (ai_provider / ai_api_key)
     * sees it as a list of one until the AI Assistant tab is saved once.
     *
     * @return list<array{provider: string, model: string, key_enc: string, enabled: bool}>
     */
    public static function aiStoredChain(): array
    {
        $out = [];
        $raw = json_decode((string) static::get('ai_providers', ''), true);
        if (is_array($raw)) {
            foreach ($raw as $e) {
                $p = (string) ($e['provider'] ?? '');
                if (\App\Support\Llm\LlmProviders::exists($p) && ! isset($out[$p])) {
                    $out[$p] = ['provider' => $p, 'model' => trim((string) ($e['model'] ?? '')), 'key_enc' => (string) ($e['key_enc'] ?? ''), 'enabled' => ! empty($e['enabled'])];
                }
            }
        } elseif (($legacy = (string) static::get('ai_api_key', '')) !== '') {
            $p = (string) static::get('ai_provider', 'gemini');
            $p = \App\Support\Llm\LlmProviders::exists($p) ? $p : 'gemini';
            $out[$p] = ['provider' => $p, 'model' => trim((string) static::get('ai_model', '')), 'key_enc' => $legacy, 'enabled' => true];
        }

        return array_values($out);
    }

    /** Save one per-company value for a company other than the current one (e.g. from the Companies screen). */
    public static function setForCompany(int $companyId, string $key, ?string $value): void
    {
        $row = static::withTrashed()->where('company_id', $companyId)->where('setting_key', $key)->first();
        if ($row) {
            if ($row->trashed()) {
                $row->restore();
            }
            $row->setting_value = $value;
            $row->save();
        } else {
            static::query()->create(['company_id' => $companyId, 'setting_key' => $key, 'setting_value' => $value]);
        }
        self::$memo = [];
        Cache::forget(self::CACHE_PREFIX.$companyId);
    }

    /** This company's own value for a key (no fallback), or null when never saved. */
    public static function companyValue(int $companyId, string $key): ?string
    {
        return static::query()->where('company_id', $companyId)->where('setting_key', $key)->value('setting_value');
    }

    /** Application name and logo: a company may set its own, key by key (non-empty wins), else the global default. */
    public const BRANDING_KEYS = ['app_name', 'app_logo'];

    /** Dashboard auto refresh: a group like SMTP: the company's own pair, else the global default. */
    public const DASHBOARD_KEYS = ['dashboard_auto_refresh', 'dashboard_refresh_seconds'];

    /** Marker row that tells a company has its own group (all-or-nothing groups). */
    private const GROUP_MARKERS = ['mail' => 'mail_enabled', 'dashboard' => 'dashboard_auto_refresh'];

    /** @return list<string> keys a company may override (the rest of the global default applies otherwise) */
    public static function overridableKeys(): array
    {
        return array_merge(self::MAIL_KEYS, self::BRANDING_KEYS, self::DASHBOARD_KEYS);
    }

    /** @return list<string> */
    public static function groupKeys(string $group): array
    {
        return match ($group) {
            'mail' => self::MAIL_KEYS,
            'branding' => self::BRANDING_KEYS,
            'dashboard' => self::DASHBOARD_KEYS,
            default => [],
        };
    }

    /**
     * SMTP group. A company may keep its own (company_id = its id); otherwise the global default
     * (company_id NULL, set by a super admin) applies, then the server .env. The group is never mixed.
     */
    public const MAIL_KEYS = ['mail_enabled', 'mail_host', 'mail_port', 'mail_encryption', 'mail_username', 'mail_password', 'mail_from_address', 'mail_from_name'];

    /**
     * Company the settings belong to: the current/forced company; with no context at all
     * (login page, bare CLI) the default (lowest id) company so branding still shows.
     */
    public static function companyId(): int
    {
        try {
            $current = app(CurrentCompany::class);
            if ($current->hasContext()) {
                return $current->id();
            }

            return (int) Cache::remember('app_settings.default_company', 600, fn () => (int) DB::table('companies')->whereNull('deleted_at')->orderBy('id')->value('id'));
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return array<string, ?string> */
    public static function allValues(): array
    {
        $cid = static::companyId();

        // In-process memo: get() is called hundreds of times per page (Cron Jobs alone ~325), and with the
        // database cache driver every Cache::rememberForever() is a query. Short TTL keeps long-running
        // workers fresh; every write below clears it.
        $hit = self::$memo[$cid] ?? null;
        if ($hit !== null && (microtime(true) - $hit[0]) < self::MEMO_TTL) {
            return $hit[1];
        }

        $values = static::loadAllValues($cid);
        self::$memo[$cid] = [microtime(true), $values];

        return $values;
    }

    /** Settings cache is dropped on every write; the in-process memo must go with it. */
    public static function flushMemo(): void
    {
        self::$memo = [];
    }

    /** @return array<string, ?string> */
    private static function loadAllValues(int $cid): array
    {
        try {
            return Cache::rememberForever(self::CACHE_PREFIX.$cid, function () use ($cid) {
                if (! Schema::hasTable('app_settings')) {
                    return [];
                }
                if (! Schema::hasColumn('app_settings', 'company_id')) {
                    return static::query()->pluck('setting_value', 'setting_key')->all();
                }

                $own = [];
                $global = [];
                $rows = static::query()
                    ->where(fn ($q) => $q->where('company_id', $cid)
                        ->orWhere(fn ($g) => $g->whereNull('company_id')->whereIn('setting_key', array_merge(self::GLOBAL_KEYS, self::overridableKeys()))))
                    ->get(['company_id', 'setting_key', 'setting_value']);
                foreach ($rows as $r) {
                    if ($r->company_id === null) {
                        $global[$r->setting_key] = $r->setting_value;
                    } else {
                        $own[$r->setting_key] = $r->setting_value;
                    }
                }

                $out = $own;
                foreach (self::GLOBAL_KEYS as $k) {
                    if (array_key_exists($k, $global)) {
                        $out[$k] = $global[$k];
                    }
                }
                // SMTP and dashboard refresh: the company's own group wins as a whole; with none saved the global default applies.
                foreach (self::GROUP_MARKERS as $group => $marker) {
                    if (! array_key_exists($marker, $own)) {
                        foreach (self::groupKeys($group) as $k) {
                            unset($out[$k]);
                            if (array_key_exists($k, $global)) {
                                $out[$k] = $global[$k];
                            }
                        }
                    }
                }
                // Name and logo: key by key, the company's own non-empty value, else the global default.
                foreach (self::BRANDING_KEYS as $k) {
                    if (($own[$k] ?? '') === '' && array_key_exists($k, $global)) {
                        $out[$k] = $global[$k];
                    }
                }

                return $out;
            });
        } catch (\Throwable) {
            return [];
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = static::allValues()[$key] ?? null;

        return ($value === null || $value === '') ? $default : $value;
    }

    /**
     * @param  array<string, ?string>  $values
     * @param  bool  $global  save the overridable keys (SMTP, name/logo, dashboard refresh) as the global default
     *                        (company_id NULL) instead of for this company
     */
    public static function setMany(array $values, bool $global = false): void
    {
        $cid = static::companyId();
        $shared = false;
        foreach ($values as $key => $value) {
            $isGlobal = in_array($key, self::GLOBAL_KEYS, true) || ($global && in_array($key, self::overridableKeys(), true));
            $shared = $shared || $isGlobal;
            // withTrashed: a soft-deleted row still owns the unique (company_id, setting_key) index, so restore it instead of inserting a duplicate.
            $companyId = $isGlobal ? null : $cid;
            $row = static::withTrashed()->where('company_id', $companyId)->where('setting_key', $key)->first();
            if ($row) {
                if ($row->trashed()) {
                    $row->restore();
                }
                $row->setting_value = $value;
                $row->save();
            } else {
                static::query()->create(['company_id' => $companyId, 'setting_key' => $key, 'setting_value' => $value]);
            }
        }
        // Shared rows show up in every company's cache, so drop them all.
        self::$memo = [];
        Cache::forget(self::CACHE_PREFIX.$cid);
        if ($shared) {
            static::forgetAllCaches();
        }
    }

    public static function forgetAllCaches(): void
    {
        foreach (DB::table('companies')->whereNull('deleted_at')->pluck('id') as $id) {
            Cache::forget(self::CACHE_PREFIX.$id);
        }
    }

    /**
     * Where a group's value comes from for the current company: 'company' (its own), 'global' (default set by a
     * super admin) or 'default' (built-in / .env). For name/logo it is 'company' when any of them is its own.
     */
    public static function groupSource(string $group): string
    {
        $keys = $group === 'branding' ? self::BRANDING_KEYS : [self::GROUP_MARKERS[$group] ?? ($group === 'mail' ? 'mail_enabled' : '')];
        try {
            $own = static::query()->where('company_id', static::companyId())->whereIn('setting_key', $keys)->get(['setting_value']);
            if ($group === 'branding' ? $own->contains(fn ($r) => (string) $r->setting_value !== '') : $own->isNotEmpty()) {
                return 'company';
            }
            if (static::query()->whereNull('company_id')->whereIn('setting_key', $keys)->get(['setting_value'])->contains(fn ($r) => $group !== 'branding' || (string) $r->setting_value !== '')) {
                return 'global';
            }
        } catch (\Throwable) {
            // fall through
        }

        return 'default';
    }

    /** Which SMTP group applies to the current company: 'company', 'global' or 'env' (server .env). */
    public static function mailSource(): string
    {
        $s = static::groupSource('mail');

        return $s === 'default' ? 'env' : $s;
    }

    /**
     * The global default values (company_id NULL) for some keys. @param list<string> $keys @return array<string, ?string>
     */
    public static function globalValues(array $keys): array
    {
        try {
            return static::query()->whereNull('company_id')->whereIn('setting_key', $keys)->pluck('setting_value', 'setting_key')->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** Value stored for ONE scope only (this company's own, or the global default), without any fallback. */
    public static function ownValue(string $key, bool $global): ?string
    {
        return static::query()->where('company_id', $global ? null : static::companyId())->where('setting_key', $key)->value('setting_value');
    }

    /** Remove this company's own rows for some keys so the global default applies again. @param list<string> $keys */
    public static function clearCompany(array $keys): void
    {
        $cid = static::companyId();
        static::query()->where('company_id', $cid)->whereIn('setting_key', $keys)->forceDelete();
        self::$memo = [];
        Cache::forget(self::CACHE_PREFIX.$cid);
    }

    /** The global default SMTP group (never includes the password). @return array<string, ?string> */
    public static function globalMailValues(): array
    {
        try {
            return static::query()->whereNull('company_id')->whereIn('setting_key', array_diff(self::MAIL_KEYS, ['mail_password']))
                ->pluck('setting_value', 'setting_key')->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** Remove this company's own SMTP group so the global default applies again. */
    public static function clearCompanyMail(): void
    {
        static::query()->where('company_id', static::companyId())->whereIn('setting_key', self::MAIL_KEYS)->forceDelete();
        self::$memo = [];
        Cache::forget(self::CACHE_PREFIX.static::companyId());
    }

    /** Decrypted SMTP password stored for ONE scope only (never the other one), for "blank password keeps it". */
    public static function ownMailPassword(bool $global): ?string
    {
        $raw = static::query()->where('company_id', $global ? null : static::companyId())->where('setting_key', 'mail_password')->value('setting_value');
        if (! $raw) {
            return null;
        }
        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Whether this scope already has a stored SMTP password (for the "••••" placeholder). */
    public static function hasOwnMailPassword(bool $global): bool
    {
        return (bool) static::query()->where('company_id', $global ? null : static::companyId())->where('setting_key', 'mail_password')->value('setting_value');
    }

    public static function getSecret(string $key): ?string
    {
        $raw = static::get($key);
        if (! $raw) {
            return null;
        }
        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Encrypted text, or '' for an empty value (clears the setting). */
    public static function encryptOrEmpty(string $plain): string
    {
        return $plain === '' ? '' : Crypt::encryptString($plain);
    }

    public static function encrypt(string $plain): string
    {
        return Crypt::encryptString($plain);
    }

    /**
     * Laravel SMTP mailer config from stored (or submitted) values.
     *
     * @param  array<string, mixed>  $v  keys: mail_host, mail_port, mail_encryption, mail_username, mail_password
     */
    public static function smtpConfig(array $v): array
    {
        $enc = $v['mail_encryption'] ?? 'tls';

        return [
            'transport' => 'smtp',
            'scheme' => $enc === 'ssl' ? 'smtps' : 'smtp',
            'host' => $v['mail_host'] ?? '127.0.0.1',
            'port' => (int) ($v['mail_port'] ?? 587),
            'username' => ($v['mail_username'] ?? '') !== '' ? $v['mail_username'] : null,
            'password' => ($v['mail_password'] ?? '') !== '' ? $v['mail_password'] : null,
            'timeout' => 20,
            'auto_tls' => $enc === 'tls',
        ];
    }

    /** Resolved version string: the typed one, or (auto mode) the latest git tag / short commit. */
    public static function version(): string
    {
        $manual = static::get('app_version', 'v2.0');
        if (static::get('version_mode', 'manual') !== 'auto') {
            return $manual;
        }

        // Shared hosts often disable exec(); fall back to the manual version instead of crashing.
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (! function_exists('exec') || in_array('exec', $disabled, true)) {
            return $manual;
        }

        return Cache::remember('app_settings.auto_version', 3600, function () use ($manual) {
            // "<base version>.<number of commits>", e.g. v2.0 -> v2.0.57. Grows with every commit.
            try {
                $out = [];
                $code = 1;
                @exec('git -C '.escapeshellarg(base_path()).' rev-list --count HEAD 2>&1', $out, $code);
                $count = trim($out[0] ?? '');

                return ($code === 0 && ctype_digit($count)) ? rtrim($manual, '.').'.'.$count : $manual;
            } catch (\Throwable) {
                return $manual;
            }
        });
    }
}
