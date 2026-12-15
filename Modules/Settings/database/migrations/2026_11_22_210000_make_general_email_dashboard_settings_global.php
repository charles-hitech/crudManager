<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Application name/logo, developer emails, SMTP and dashboard auto-refresh become server-wide
 * (company_id NULL). Values previously stored per company (including the default company's)
 * are IGNORED and removed: nothing is carried over, the super admin sets them once again.
 * Until then the built-in defaults / .env apply.
 */
return new class extends Migration
{
    private const KEYS = [
        'app_name', 'app_logo', 'developer_email',
        'mail_enabled', 'mail_host', 'mail_port', 'mail_encryption', 'mail_username', 'mail_password', 'mail_from_address', 'mail_from_name',
        'dashboard_auto_refresh', 'dashboard_refresh_seconds',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('app_settings') || ! Schema::hasColumn('app_settings', 'company_id')) {
            return;
        }

        // Drop only the company-wise rows; any existing global (NULL) row is kept.
        DB::table('app_settings')->whereIn('setting_key', self::KEYS)->whereNotNull('company_id')->delete();

        foreach (DB::table('companies')->pluck('id') as $id) {
            Cache::forget('app_settings.all.'.$id);
        }
        Cache::forget('app_settings.all.0');
    }

    public function down(): void
    {
        // Data removal; nothing to restore.
    }
};
