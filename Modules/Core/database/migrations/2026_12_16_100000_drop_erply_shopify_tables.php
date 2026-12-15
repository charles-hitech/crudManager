<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The ERPLY / Shopify integrations were removed. Drop their data tables (children first) and leftover credential / option
 * settings. Idempotent: tables or rows that are already gone are skipped. down() is empty: the dropped data cannot be restored.
 */
return new class extends Migration
{
    private const TABLES = [
        'erply_invoices_lines', 'erply_invoices', 'erply_payments',
        'erply_credit_note_lines', 'erply_credit_notes',
        'erply_purchase_order_lines', 'erply_purchase_orders',
        'erply_inventory_adjustment_lines', 'erply_inventory_adjustments',
        'erply_brands',
        'shopify_order_lines', 'shopify_orders', 'shopify_customer_addresses', 'shopify_customers',
        'shopify_products', 'shopify_locations',
        'customer_mappings', 'supplier_mappings', 'product_mappings',
        'product_recipe_components', 'product_stocks', 'warehouses', 'push_conditions',
    ];

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->disableForeignKeyConstraints();
        try {
            foreach (self::TABLES as $table) {
                $schema->dropIfExists($table);
            }
        } finally {
            $schema->enableForeignKeyConstraints();
        }

        if ($schema->hasTable('settings') && $schema->hasColumn('settings', 'setting_key')) {
            $this->connectionDb()->table('settings')
                ->where(function ($q) {
                    $q->where('setting_key', 'like', 'erply\_%')->orWhere('setting_key', 'like', 'shopify\_%');
                })->delete();
        }
    }

    public function down(): void
    {
        // Irreversible: the data was dropped on purpose.
    }

    private function connectionDb()
    {
        return \Illuminate\Support\Facades\DB::connection($this->getConnection());
    }
};
