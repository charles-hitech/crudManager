<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Settings -> System Monitor (super admin only, view-only): server, disk, cron and database information.
 * No role permissions are inserted: access is decided in code (MenuAccessService::SUPER_ONLY), and any stored
 * permission for another role is removed.
 */
return new class extends Migration
{
    private const KEY = 'system-monitor';

    public function up(): void
    {
        if (! DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            DB::table('menu_items')->insert([
                'menu_key' => self::KEY, 'label' => 'System Monitor', 'description' => 'Server storage, CPU / memory, cron jobs and database size per table (super admin, view only)',
                'icon' => 'activity', 'route' => '/settings/system-monitor', 'section' => 'Settings', 'sort_order' => 154,
                'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('menu_role_permissions')->where('menu_key', self::KEY)->where('role', '!=', 'superadmin')->delete();
    }

    public function down(): void
    {
        DB::table('menu_role_permissions')->where('menu_key', self::KEY)->delete();
        DB::table('menu_items')->where('menu_key', self::KEY)->delete();
    }
};
