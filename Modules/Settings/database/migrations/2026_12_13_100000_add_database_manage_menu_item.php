<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Database Manage" sidebar menu: opens Migrations & schema (structure, operations, SQL query, import / export) directly.
 * Label, icon and order are managed in Menu Manager. Super admin only (MenuAccessService::SUPER_ONLY), so no role permissions.
 */
return new class extends Migration
{
    private const KEY = 'database-manage';

    public function up(): void
    {
        if (! DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            DB::table('menu_items')->insert([
                'menu_key' => self::KEY, 'label' => 'Database Manage', 'description' => 'Migrations & schema: table structure, operations, SQL query, import and export (super admin only)',
                'icon' => 'database-gear', 'route' => '/settings/database-manage', 'section' => 'Setting', 'sort_order' => 155,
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
