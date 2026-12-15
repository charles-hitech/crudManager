<?php

namespace Modules\Core\Tenancy;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Company\Models\Company;

/**
 * Points the "tenant" connection at the current company's own database.
 *
 * Safe by default: until a company has db_ready = true and a db_name, nothing is switched and
 * connectionName() returns null, so models and CompanyDB keep using the default (central) connection
 * exactly as before. That also means one PDO connection, so transactions behave as they always did.
 */
class TenantManager
{
    public const CONNECTION = 'tenant';

    /** Company id the tenant connection currently points at (null = fallback to the default connection). */
    private static ?int $activeId = null;

    /** Company id last resolved, so repeated connect calls for the same company cost nothing. */
    private static ?int $resolvedId = null;

    /** Settings key (global, company_id NULL) and cache key for the multi-tenancy switch. */
    public const SETTING_KEY = 'multitenancy_enabled';

    public const CACHE_KEY = 'tenancy.enabled';

    private static ?bool $enabled = null;

    /**
     * Master switch (Settings > General, super admin). OFF = the whole app uses the default database exactly
     * like before multi-tenancy. Read straight from app_settings (not AppSetting::allValues(), which would
     * ask CurrentCompany and loop back here). A missing row means OFF.
     */
    public static function enabled(): bool
    {
        if (self::$enabled !== null) {
            return self::$enabled;
        }

        try {
            return self::$enabled = (bool) Cache::rememberForever(self::CACHE_KEY, fn () => DB::table('app_settings')
                ->whereNull('company_id')->where('setting_key', self::SETTING_KEY)->whereNull('deleted_at')->value('setting_value') === '1');
        } catch (\Throwable) {
            return self::$enabled = false;
        }
    }

    /** Call after the switch is saved so this process and the cache pick the new value up. */
    public static function forgetEnabled(): void
    {
        self::$enabled = null;
        Cache::forget(self::CACHE_KEY);
        self::disconnect();
    }

    /** Connection name tenant data should use: "tenant" when a company database is active, else null (default). */
    public static function connectionName(): ?string
    {
        return self::$activeId !== null ? self::CONNECTION : null;
    }

    /** The central (shared) connection name: always the app default. */
    public static function centralName(): ?string
    {
        return null;
    }

    public static function activeId(): ?int
    {
        return self::$activeId;
    }

    /** Switch by company id (0/null = none). Used by CurrentCompany so cron/CLI/web all go through here. */
    public static function connectById(?int $companyId): void
    {
        if (! $companyId || ! self::enabled()) {
            self::disconnect();

            return;
        }
        if (self::$resolvedId === $companyId) {
            return;
        }

        try {
            $company = Company::withTrashed()->find($companyId);
        } catch (\Throwable) {
            $company = null; // companies columns not migrated yet
        }

        $company ? self::connect($company) : self::disconnect();
        self::$resolvedId = $companyId;
    }

    public static function connect(Company $company): void
    {
        if (! self::enabled() || ! $company->tenancy_enabled || ! $company->db_ready || ! $company->db_name) {
            self::disconnect();
            self::$resolvedId = (int) $company->id;

            return;
        }

        self::configure($company);
        self::$activeId = (int) $company->id;
        self::$resolvedId = (int) $company->id;
    }

    /**
     * Point the "tenant" connection at a company's database WITHOUT making it the active one.
     * For setup work (create / migrate / test) that names the connection explicitly.
     */
    public static function configure(Company $company, bool $withDatabase = true): void
    {
        $base = config('database.connections.'.self::CONNECTION);
        config(['database.connections.'.self::CONNECTION => array_merge($base, array_filter([
            'database' => $withDatabase ? $company->db_name : null,
            'host' => $company->db_host,
            'username' => $company->db_username,
            'password' => $company->db_password,
        ], fn ($v) => $v !== null && $v !== ''))]);
        if (! $withDatabase) {
            config(['database.connections.'.self::CONNECTION.'.database' => null]);
        }

        DB::purge(self::CONNECTION);
    }

    /** Connection tenant data uses right now (the company's own database when active, else the default one). */
    public static function connection(): Connection
    {
        return DB::connection(self::connectionName());
    }

    /** Schema builder for the same connection (hasTable / hasColumn on tenant tables). */
    public static function schema(): Builder
    {
        return Schema::connection(self::connectionName());
    }

    public static function disconnect(): void
    {
        if (self::$activeId !== null) {
            DB::purge(self::CONNECTION);
        }
        self::$activeId = null;
        self::$resolvedId = null;
    }

    /** Run $fn against $company's database, then restore whatever was active before. */
    public static function run(Company $company, \Closure $fn): mixed
    {
        $previous = self::$resolvedId;
        self::connect($company);
        try {
            return $fn();
        } finally {
            self::connectById($previous);
        }
    }
}
