<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Settings -> AI Assistant tab (which AI service answers the SyncCare Agent's unmatched questions, per company) as a menu
 * item, so label / icon / order are managed in Menu Manager. Super admin only (MenuAccessService::SUPER_ONLY), so no role permissions.
 */
return new class extends Migration
{
    private const KEY = 'settings-ai';

    public function up(): void
    {
        if (DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            return;
        }

        DB::table('menu_items')->insert([
            'menu_key' => self::KEY, 'label' => 'AI Assistant', 'description' => 'AI service, key and limits for the SyncCare Agent, per company',
            'icon' => 'stars', 'route' => '/settings/ai', 'section' => 'Setting', 'sort_order' => 155,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('menu_role_permissions')->where('menu_key', self::KEY)->delete();
        DB::table('menu_items')->where('menu_key', self::KEY)->delete();
    }
};
