<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Settings -> Cron Jobs tab as a menu item, so label / icon / order / role access are managed in Menu Manager. */
return new class extends Migration
{
    private const KEY = 'settings-cron';

    public function up(): void
    {
        if (DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            return;
        }

        DB::table('menu_items')->insert([
            'menu_key' => self::KEY, 'label' => 'Cron Jobs', 'description' => 'Sync schedule, cron access key and custom jobs',
            'icon' => 'clock-history', 'route' => '/settings/cron', 'section' => 'Settings', 'sort_order' => 152,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Same role access as the Integration (settings) item.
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
