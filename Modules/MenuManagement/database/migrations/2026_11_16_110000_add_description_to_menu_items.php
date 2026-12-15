<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Adds a short, editable description to each menu item (shown in the top-menu dropdowns). */
return new class extends Migration
{
    private const DESCRIPTIONS = [
        'dashboard' => 'Overview of sync health and recent activity',
        'product-mapping' => 'Products synced between ERPLY and Shopify',
        'supplier-mapping' => 'Supplier records and their ERPLY mapping',
        'orders' => 'Sales orders pulled from ERPLY',
        'invoices' => 'Sales invoices and their sync status',
        'purchase-invoices' => 'Supplier invoices pulled from ERPLY',
        'purchase-orders' => 'Purchase orders raised with suppliers',
        'payment-sync' => 'Customer payments and reconciliation',
        'inventory' => 'Stock registrations and write-offs',
        'logs' => 'Complete audit trail of system actions',
        'sync' => 'Start a manual sync run',
        'sync-history' => 'Past sync runs and their outcomes',
        'sync-records' => 'Every record handled by the sync',
        'settings' => 'API credentials and sync options',
        'roles' => 'Roles and what each can access',
        'users' => 'User accounts and their roles',
        'mode-switch' => 'Switch between Demo and Live mode',
        'menu-manager' => 'Rename, reorder and regroup menus',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('menu_items', 'description')) {
            Schema::table('menu_items', function (Blueprint $table) {
                $table->string('description', 200)->nullable()->after('label');
            });
        }

        foreach (self::DESCRIPTIONS as $key => $text) {
            DB::table('menu_items')->where('menu_key', $key)->whereNull('description')->update(['description' => $text]);
        }
    }

    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
