<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Workflow page (cron job status, last error, error count) as a menu item managed in Menu Manager. */
return new class extends Migration
{
    private const KEY = 'workflow';

    public function up(): void
    {
        if (DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            return;
        }

        DB::table('menu_items')->insert([
            'menu_key' => self::KEY, 'label' => 'Workflow', 'description' => 'Cron job status, last error and error count',
            'icon' => 'diagram-3', 'route' => '/workflow', 'section' => 'Settings', 'sort_order' => 151,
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
