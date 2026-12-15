<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The footer Voice agent is no longer a menu: a super admin switches it on/off in Settings -> General.
 * Removes the "voice" menu row and its role / company access.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_menus')) {
            DB::table('company_menus')->where('menu_key', 'voice')->delete();
        }
        DB::table('menu_role_permissions')->where('menu_key', 'voice')->delete();
        DB::table('menu_items')->where('menu_key', 'voice')->delete();
    }

    public function down(): void
    {
        if (! DB::table('menu_items')->where('menu_key', 'voice')->exists()) {
            DB::table('menu_items')->insert([
                'menu_key' => 'voice', 'label' => 'Voice', 'description' => 'Footer voice and text agent (English).', 'icon' => 'mic',
                'route' => '/voice', 'section' => 'Dashboard', 'sort_order' => 12, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
};
