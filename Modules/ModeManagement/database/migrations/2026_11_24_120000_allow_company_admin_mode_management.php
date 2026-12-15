<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Mode Management (mode-switch) is open to super admins and company admins (role "admin"), see
 * MenuAccessService::ADMIN_OR_SUPER. An earlier migration removed the admin role's permission; give it back
 * (write access) so the role screen and sidebar match what the code allows. Other roles stay without it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('menu_items')->where('menu_key', 'mode-switch')->exists()) {
            return;
        }

        DB::table('menu_role_permissions')->updateOrInsert(
            ['menu_key' => 'mode-switch', 'role' => 'admin'],
            ['access_level' => 'write']
        );
    }

    public function down(): void
    {
        DB::table('menu_role_permissions')->where('menu_key', 'mode-switch')->where('role', 'admin')->delete();
    }
};
