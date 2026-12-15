<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Settings -> Socket tab (live updates server, connection and company switches) as a menu item, so label / icon /
 * order are managed in Menu Manager. Super admin only (MenuAccessService::SUPER_ONLY), so no role permissions.
 */
return new class extends Migration
{
    private const KEY = 'settings-socket';

    public function up(): void
    {
        if (DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            return;
        }

        DB::table('menu_items')->insert([
            'menu_key' => self::KEY, 'label' => 'Socket', 'description' => 'Live updates server, connection and per company switches',
            'icon' => 'broadcast', 'route' => '/settings/socket', 'section' => 'Setting', 'sort_order' => 153,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('menu_role_permissions')->where('menu_key', self::KEY)->delete();
        DB::table('menu_items')->where('menu_key', self::KEY)->delete();
    }
};
