<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_role_permissions', function (Blueprint $table) {
            $table->string('role', 50)->change();
        });

        $now = now();
        $add = [
            ['menu-manager', 'Menu Manager', 'layout-sidebar', '/menu-manager', 'Administration', 180],
            ['roles', 'Roles', 'shield-lock', '/roles', 'Administration', 165],
        ];
        foreach ($add as [$key, $label, $icon, $route, $section, $sort]) {
            if (! DB::table('menu_items')->where('menu_key', $key)->exists()) {
                DB::table('menu_items')->insert([
                    'menu_key' => $key, 'label' => $label, 'icon' => $icon, 'route' => $route,
                    'section' => $section, 'sort_order' => $sort, 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        // Existing superadmin role already bypasses checks; give admin parity with the old
        // hardcoded behaviour (admin could reach users/settings/mode via role:admin).
        foreach (['users', 'settings', 'mode-switch'] as $key) {
            if (! DB::table('menu_items')->where('menu_key', $key)->exists()) {
                continue;
            }
            DB::table('menu_role_permissions')->updateOrInsert(
                ['menu_key' => $key, 'role' => 'admin'],
                ['access_level' => 'write']
            );
        }
    }

    public function down(): void
    {
        DB::table('menu_items')->whereIn('menu_key', ['menu-manager', 'roles'])->delete();
    }
};
