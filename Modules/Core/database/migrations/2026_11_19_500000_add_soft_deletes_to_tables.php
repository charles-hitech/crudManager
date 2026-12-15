<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Soft deletes for every table except pivots (company_user, company_menus), Laravel's own tables,
 * and erply_payments / product_recipe_components (they already track Erply-side deletes in deleted_at).
 */
return new class extends Migration
{
    private array $tables = [
        'users', 'roles', 'companies', 'modes', 'menu_items', 'menu_role_permissions',
        'settings', 'app_settings', 'activity_log', 'sync_log', 'sync_state', 'api_payloads',
        'customer_mappings', 'supplier_mappings', 'product_mappings',
        'erply_invoices', 'erply_invoices_lines',
        'erply_credit_notes', 'erply_credit_note_lines',
        'erply_purchase_orders', 'erply_purchase_order_lines',
        'erply_inventory_adjustments', 'erply_inventory_adjustment_lines',
    ];

    public function up(): void
    {
        foreach ($this->tables as $name) {
            if (! Schema::hasTable($name) || Schema::hasColumn($name, 'deleted_at')) {
                continue;
            }
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->softDeletes();
                $table->index('deleted_at', "idx_{$name}_deleted_at");
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $name) {
            if (! Schema::hasTable($name) || ! Schema::hasColumn($name, 'deleted_at')) {
                continue;
            }
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex("idx_{$name}_deleted_at");
                $table->dropColumn('deleted_at');
            });
        }
    }
};
