<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Login Security: every unauthorized sign-in (IP, username tried, browser details), locks, the permanent IP blacklist and
 * block / unblock history. Super admin only: access is decided in code (MenuAccessService::SUPER_ONLY), so no role
 * permissions are inserted and any stored one for another role is removed.
 */
return new class extends Migration
{
    private const KEY = 'login-security';

    public function up(): void
    {
        if (! DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            DB::table('menu_items')->insert([
                'menu_key' => self::KEY, 'label' => 'Login Security', 'description' => 'Unauthorized sign-in attempts, locked and blacklisted IPs, block / unblock history (super admin only)',
                'icon' => 'shield-exclamation', 'route' => '/settings/login-security', 'section' => 'Setting', 'sort_order' => 156,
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
