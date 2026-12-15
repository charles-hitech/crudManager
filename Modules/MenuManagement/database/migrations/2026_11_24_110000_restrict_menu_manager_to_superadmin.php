<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Menu Management (menu-manager) is for super admins only (MenuAccessService::SUPER_ONLY). Drop the role
 * permissions of every other role so role screens do not show access that no longer works. The code check
 * applies whatever is stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('menu_role_permissions')
            ->where('menu_key', 'menu-manager')
            ->where('role', '!=', 'superadmin')
            ->delete();
    }

    public function down(): void
    {
        // Data removal; nothing to restore.
    }
};
