<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\MenuManagement\Support\MenuOrder;

/**
 * The ERPLY and Shopify modules were removed. Take their menus (ERPLY + Shopify sidebar sections and the
 * sync-history / sync-records log pages) out of the sidebar, the role grants and every company's menu list, and drop
 * the saved schedule / run history of their cron jobs. Tables and tenant data (erply_*, shopify_*) are NOT touched.
 * Menu rows are soft-deleted where the table supports it, so they can be restored by hand.
 */
return new class extends Migration
{
    /** Menu keys that belonged to the removed modules. */
    private const KEYS = [
        'product-mapping', 'supplier-mapping', 'brand-mapping', 'customer-mapping', 'orders', 'invoices',
        'purchase-invoices', 'purchase-orders', 'payment-sync', 'inventory', 'product-stock', 'warehouses',
        'sync-history', 'sync-records',
    ];

    /** Keys of the cron jobs that were removed from config/cron_jobs.php. */
    private const JOBS = [
        'products_pull', 'stock_pull', 'product_stock_pull', 'warehouses_pull', 'customers_pull', 'suppliers_pull', 'brands_pull',
        'sales_invoices_pull', 'sales_orders_pull', 'payments_pull', 'payments_deletions', 'credit_notes_pull',
        'purchase_invoices_pull', 'purchase_orders_pull', 'inventory_adjustments_pull', 'recipes_pull',
        'shopify_push_products', 'shopify_push_inventory', 'shopify_push_orders', 'shopify_push_customers', 'shopify_locations_pull',
        'shopify_pull_products', 'shopify_pull_customers', 'shopify_pull_orders',
        'erply_push_customers', 'erply_push_addresses', 'erply_push_products', 'erply_push_orders',
        'shopify_push_suppliers', 'shopify_push_brands',
    ];

    public function up(): void
    {
        if (Schema::hasTable('menu_items')) {
            $q = DB::table('menu_items')->where(fn ($w) => $w
                ->whereIn('section', ['ERPLY', 'Shopify'])
                ->orWhereIn('menu_key', self::KEYS)
                ->orWhere('menu_key', 'like', 'shopify-%')
                ->orWhere('menu_key', 'like', 'erply-push-%'));
            $keys = (clone $q)->pluck('menu_key')->all();

            if ($keys) {
                foreach (['menu_role_permissions', 'company_menus'] as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->whereIn('menu_key', $keys)->delete();
                    }
                }
                $this->remove('menu_items', fn ($t) => DB::table($t)->whereIn('menu_key', $keys));
            }
            MenuOrder::normalize();
        }

        if (Schema::hasTable('app_settings')) {
            $this->remove('app_settings', function ($t) {
                $q = DB::table($t)->where(function ($w) {
                    foreach (self::JOBS as $job) {
                        $w->orWhere('setting_key', 'like', 'cron\\_'.str_replace('_', '\\_', $job).'\\_%');
                    }
                    $w->orWhere('setting_key', 'like', 'erply\\_%')->orWhere('setting_key', 'like', 'shopify\\_%');
                });

                return $q;
            });

            // Custom cron jobs that ran a removed sync:* / shopify:* command would only fail every run.
            $rows = DB::table('app_settings')->where('setting_key', 'cron_custom_jobs')->get(['id', 'setting_value']);
            foreach ($rows as $row) {
                $defs = json_decode((string) $row->setting_value, true);
                if (! is_array($defs)) {
                    continue;
                }
                $kept = array_values(array_filter($defs, fn ($d) => ! preg_match('/^(sync|shopify):/', (string) ($d['command'] ?? ''))
                    && ! preg_match('#/v1/(erply|shopify)/#', (string) ($d['url'] ?? ''))));
                if (count($kept) !== count($defs)) {
                    DB::table('app_settings')->where('id', $row->id)->update(['setting_value' => json_encode($kept)]);
                }
            }
        }
    }

    public function down(): void
    {
        // Removed menus / settings are not restored automatically (soft-deleted rows can be restored by hand).
    }

    /** Soft-delete when the table has deleted_at, else delete. */
    private function remove(string $table, callable $query): void
    {
        if (Schema::hasColumn($table, 'deleted_at')) {
            $query($table)->whereNull('deleted_at')->update(['deleted_at' => now()]);
        } else {
            $query($table)->delete();
        }
    }
};
