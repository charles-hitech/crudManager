<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data Studio screens now follow Roles & Permissions: offer every existing data-* menu to every company
 * (new screens are assigned when they are created, see DataScreenMenu::sync()).
 */
return new class extends Migration
{
    public function up(): void
    {
        $companies = DB::table('companies')->pluck('id');
        $keys = DB::table('menu_items')->where('menu_key', 'like', 'data-%')->pluck('menu_key');

        foreach ($keys as $key) {
            foreach ($companies as $id) {
                DB::table('company_menus')->insertOrIgnore(['company_id' => $id, 'menu_key' => $key]);
            }
        }
    }

    public function down(): void
    {
        DB::table('company_menus')->where('menu_key', 'like', 'data-%')->delete();
    }
};
