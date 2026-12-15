<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Manual sync was removed (syncing now runs only from cron), so the "Run Sync"
 * menu item and its role permissions go too. Activity Logs becomes:
 * Audit Log, Sync History, Sync Records.
 */
return new class extends Migration
{
    private const SORT = ['logs' => 110, 'sync-history' => 120, 'sync-records' => 130];

    public function up(): void
    {
        DB::table('menu_role_permissions')->where('menu_key', 'sync')->delete();
        DB::table('menu_items')->where('menu_key', 'sync')->delete();

        foreach (self::SORT as $key => $sort) {
            DB::table('menu_items')->where('menu_key', $key)->update(['sort_order' => $sort, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Intentionally a no-op: manual sync is gone for good.
    }
};
