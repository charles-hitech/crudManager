<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Global switch for one database per company (Settings > General, super admin).
 * Seeded ON when a company already runs on its own database (so nothing changes for it), otherwise OFF.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_settings') || ! Schema::hasColumn('app_settings', 'company_id')) {
            return;
        }
        if (DB::table('app_settings')->whereNull('company_id')->where('setting_key', 'multitenancy_enabled')->exists()) {
            return;
        }

        $inUse = Schema::hasTable('companies') && Schema::hasColumn('companies', 'db_ready')
            && DB::table('companies')->where('db_ready', 1)->exists();

        DB::table('app_settings')->insert([
            'company_id' => null, 'setting_key' => 'multitenancy_enabled', 'setting_value' => $inUse ? '1' : '0',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Cache::forget('tenancy.enabled');
    }

    public function down(): void
    {
        if (Schema::hasTable('app_settings')) {
            DB::table('app_settings')->where('setting_key', 'multitenancy_enabled')->delete();
        }
        Cache::forget('tenancy.enabled');
    }
};
