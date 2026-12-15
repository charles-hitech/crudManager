<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Global (not mode-scoped) key/value store for branding + e-mail settings, and the two new
 * Settings tabs as menu items so their label / icon / order / role access are manageable
 * from Menu Manager. Existing menu rows (and any admin edits to them) are never overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_settings')) {
            Schema::create('app_settings', function (Blueprint $table) {
                $table->id();
                $table->string('setting_key', 100)->unique();
                $table->text('setting_value')->nullable();
                $table->timestamps();
            });
        }

        // The existing "settings" item becomes the System Setting tab; the others are added.
        DB::table('menu_items')->where('menu_key', 'settings')->where('label', 'Settings')->update([
            'label' => 'System Setting',
            'description' => 'ERPLY connection and sync options',
        ]);
        DB::table('menu_items')->where('menu_key', 'settings')->update(['section' => 'Settings', 'sort_order' => 150]);

        $rows = [
            ['settings-general', 'General Setting', 'sliders', '/settings/general', 149, 'Application name, logo and version'],
            ['settings-email', 'Email Setting', 'envelope-at', '/settings/email', 151, 'SMTP server and test email'],
        ];
        foreach ($rows as [$key, $label, $icon, $route, $sort, $desc]) {
            if (DB::table('menu_items')->where('menu_key', $key)->exists()) {
                continue;
            }
            DB::table('menu_items')->insert([
                'menu_key' => $key, 'label' => $label, 'description' => $desc, 'icon' => $icon,
                'route' => $route, 'section' => 'Settings', 'sort_order' => $sort,
                'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);

            // Same role access as the existing Settings item.
            foreach (DB::table('menu_role_permissions')->where('menu_key', 'settings')->get() as $perm) {
                DB::table('menu_role_permissions')->updateOrInsert(
                    ['menu_key' => $key, 'role' => $perm->role],
                    ['access_level' => $perm->access_level]
                );
            }
        }
    }

    public function down(): void
    {
        DB::table('menu_items')->whereIn('menu_key', ['settings-general', 'settings-email'])->delete();
        Schema::dropIfExists('app_settings');
    }
};
