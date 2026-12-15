<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\MenuManagement\Support\MenuOrder;

/**
 * Sidebar parent menus: shorter names and a fixed order.
 *
 *   Overview -> Dashboard      Administration -> Admin       Activity Logs -> Logs
 *   Settings -> Setting        Shopify Sync   -> Shopify     ERPLY Sync    -> ERPLY (merges into ERPLY)
 *   "Menu Manager" becomes "Menu Management" (under Admin).
 *
 * Order: Dashboard, ERPLY, Shopify, Logs, Setting, Admin (see MenuOrder). Only rows that still carry an old
 * name are renamed, so running it twice, or after an admin renamed something in Menu Manager, is harmless.
 */
return new class extends Migration
{
    private const RENAMES = [
        'Overview' => 'Dashboard',
        'Administration' => 'Admin',
        'Activity Logs' => 'Logs',
        'Settings' => 'Setting',
        'Shopify Sync' => 'Shopify',
        'ERPLY Sync' => 'ERPLY',
    ];

    public function up(): void
    {
        foreach (self::RENAMES as $old => $new) {
            DB::table('menu_items')->where('section', $old)->update(['section' => $new]);
        }

        // Menu Management lives under the Admin parent menu.
        DB::table('menu_items')->where('menu_key', 'menu-manager')->update(['section' => 'Admin']);
        DB::table('menu_items')->where('menu_key', 'menu-manager')->where('label', 'Menu Manager')->update(['label' => 'Menu Management']);

        MenuOrder::normalize();
    }

    public function down(): void
    {
        // Item order is renumbered in up() and cannot be restored; only the names go back.
        foreach (['Dashboard' => 'Overview', 'Logs' => 'Activity Logs', 'Setting' => 'Settings', 'Shopify' => 'Shopify Sync'] as $new => $old) {
            DB::table('menu_items')->where('section', $new)->update(['section' => $old]);
        }

        DB::table('menu_items')->where('menu_key', 'menu-manager')->where('label', 'Menu Management')->update(['label' => 'Menu Manager']);
    }
};
