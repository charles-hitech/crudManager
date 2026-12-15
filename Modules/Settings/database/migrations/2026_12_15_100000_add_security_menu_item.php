<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Security (file integrity, code / package / database / website vulnerability scan) as its own menu, next to System Monitor
 * (the same page is still a tab there). Super admin only: access is decided in code (MenuAccessService::SUPER_ONLY), so no
 * role permissions are inserted and any stored one for another role is removed.
 */
return new class extends Migration
{
    private const KEY = 'security';

    public function up(): void
    {
        if (! DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            DB::table('menu_items')->insert([
                'menu_key' => self::KEY, 'label' => 'Security', 'description' => 'Security scan: changed files, code, package, database and website vulnerabilities (super admin only)',
                'icon' => 'shield-lock', 'route' => '/settings/security', 'section' => 'Setting', 'sort_order' => 155,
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
