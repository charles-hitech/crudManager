<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\MenuManagement\Support\MenuOrder;

/**
 * Main menu: adds "Analytics Report" and "Voice", and moves "System Monitor" (super admin only) next to them
 * under the Dashboard parent menu. Analytics and Voice are view-only for every role and are given to every
 * company that already has the Dashboard menu.
 */
return new class extends Migration
{
    private const ITEMS = [
        ['analytics', 'Analytics Report', 'Sync success / failure counts per entity, daily trend and top errors', 'bar-chart-line', '/analytics', 11],
        ['voice', 'Voice', 'English voice and text agent: ask for today\'s sync issues or say a menu name to open it', 'mic', '/voice', 12],
    ];

    public function up(): void
    {
        foreach (self::ITEMS as [$key, $label, $desc, $icon, $route, $sort]) {
            if (! DB::table('menu_items')->where('menu_key', $key)->exists()) {
                DB::table('menu_items')->insert([
                    'menu_key' => $key, 'label' => $label, 'description' => $desc, 'icon' => $icon, 'route' => $route,
                    'section' => 'Dashboard', 'sort_order' => $sort, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            foreach (['user', 'admin', 'superadmin'] as $role) {
                DB::table('menu_role_permissions')->updateOrInsert(['menu_key' => $key, 'role' => $role], ['access_level' => 'read']);
            }

            if (Schema::hasTable('company_menus')) {
                foreach (DB::table('company_menus')->where('menu_key', 'dashboard')->pluck('company_id') as $companyId) {
                    DB::table('company_menus')->updateOrInsert(['company_id' => $companyId, 'menu_key' => $key], []);
                }
            }
        }

        // System Monitor joins the main (Dashboard) menu; it stays super admin only (MenuAccessService::SUPER_ONLY).
        DB::table('menu_items')->where('menu_key', 'system-monitor')->update(['section' => 'Dashboard', 'sort_order' => 13]);

        MenuOrder::normalize();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('menu_key', 'system-monitor')->update(['section' => 'Setting', 'sort_order' => 154]);

        foreach (self::ITEMS as [$key]) {
            DB::table('company_menus')->where('menu_key', $key)->delete();
            DB::table('menu_role_permissions')->where('menu_key', $key)->delete();
            DB::table('menu_items')->where('menu_key', $key)->delete();
        }
    }
};
