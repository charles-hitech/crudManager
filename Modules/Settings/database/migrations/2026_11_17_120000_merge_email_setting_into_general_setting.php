<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Email settings now sit on the General Setting tab (application settings left, email right),
 * so the separate "Email Setting" menu item goes away. Saving email uses General Setting's access.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('menu_role_permissions')->where('menu_key', 'settings-email')->delete();
        DB::table('menu_items')->where('menu_key', 'settings-email')->delete();
    }

    public function down(): void
    {
        if (! DB::table('menu_items')->where('menu_key', 'settings-email')->exists()) {
            DB::table('menu_items')->insert([
                'menu_key' => 'settings-email', 'label' => 'Email Setting', 'description' => 'SMTP server and test email',
                'icon' => 'envelope-at', 'route' => '/settings/email', 'section' => 'Settings', 'sort_order' => 151,
                'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
};
