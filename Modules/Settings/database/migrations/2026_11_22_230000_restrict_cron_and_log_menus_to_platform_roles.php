<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cron Jobs (settings-cron) and Laravel Log (settings-log) are for super admins and developers only
 * (MenuAccessService::PLATFORM_ONLY). Drop the role permissions of every other role so role screens do not
 * show access that no longer works. The code check applies whatever is stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('menu_role_permissions')
            ->whereIn('menu_key', ['settings-cron', 'settings-log'])
            ->whereNotIn('role', ['superadmin', 'developer'])
            ->delete();
    }

    public function down(): void
    {
        // Data removal; nothing to restore.
    }
};
