<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Regroups the navigation into: Overview, ERPLY Sync, Activity Logs, Administration.
 * Only touches label / section / sort_order — icons, routes, active flags and role
 * permissions are left exactly as an admin configured them.
 */
return new class extends Migration
{
    /** menu_key => [label, section, sort_order] */
    private const LAYOUT = [
        'dashboard' => ['Dashboard', 'Overview', 10],

        'product-mapping' => ['Products', 'ERPLY Sync', 20],
        'supplier-mapping' => ['Suppliers', 'ERPLY Sync', 30],
        'orders' => ['Orders', 'ERPLY Sync', 40],
        'invoices' => ['Invoices', 'ERPLY Sync', 50],
        'purchase-invoices' => ['Purchase Invoices', 'ERPLY Sync', 60],
        'purchase-orders' => ['Purchase Orders', 'ERPLY Sync', 70],
        'payment-sync' => ['Payments', 'ERPLY Sync', 80],
        'inventory' => ['Inventory', 'ERPLY Sync', 90],

        'logs' => ['Audit Log', 'Activity Logs', 110],
        'sync' => ['Run Sync', 'Activity Logs', 120],
        'sync-history' => ['Sync History', 'Activity Logs', 130],
        'sync-records' => ['Sync Records', 'Activity Logs', 140],

        'settings' => ['Settings', 'Administration', 150],
        'roles' => ['Roles', 'Administration', 160],
        'users' => ['Users', 'Administration', 170],
        'mode-switch' => ['Mode Management', 'Administration', 180],
        'menu-manager' => ['Menu Manager', 'Administration', 190],
    ];

    public function up(): void
    {
        foreach (self::LAYOUT as $key => [$label, $section, $sort]) {
            DB::table('menu_items')->where('menu_key', $key)->update([
                'label' => $label,
                'section' => $section,
                'sort_order' => $sort,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Intentionally a no-op: the previous grouping is not worth restoring.
    }
};
