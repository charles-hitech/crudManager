<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Settings -> Dashboard Widgets page as a menu item managed in Menu Manager. */
return new class extends Migration
{
    private const KEY = 'settings-dashboard';

    public function up(): void
    {
        if (DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            return;
        }

        DB::table('menu_items')->insert([
            'menu_key' => self::KEY, 'label' => 'Dashboard Widgets', 'description' => 'Choose which dashboard blocks, tables and charts are shown',
            'icon' => 'grid-1x2', 'route' => '/settings/dashboard-widgets', 'section' => 'Settings', 'sort_order' => 152,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach (DB::table('menu_role_permissions')->where('menu_key', 'settings')->get() as $perm) {
            DB::table('menu_role_permissions')->updateOrInsert(
                ['menu_key' => self::KEY, 'role' => $perm->role],
                ['access_level' => $perm->access_level]
            );
        }
    }

    public function down(): void
    {
        DB::table('menu_role_permissions')->where('menu_key', self::KEY)->delete();
        DB::table('menu_items')->where('menu_key', self::KEY)->delete();
    }
};
