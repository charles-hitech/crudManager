<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * created_by / updated_by / deleted_by on every soft-delete table. Plain indexed columns (no foreign
 * keys): they are only looked up for display, and must survive a hard delete of a user. NULL means a
 * system write (cron, sync, CLI) or a row from before this migration.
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

    private array $columns = ['created_by', 'updated_by', 'deleted_by'];

    public function up(): void
    {
        foreach ($this->tables as $name) {
            if (! Schema::hasTable($name)) {
                continue;
            }
            foreach ($this->columns as $col) {
                if (Schema::hasColumn($name, $col)) {
                    continue; // e.g. users.created_by already exists
                }
                Schema::table($name, function (Blueprint $table) use ($name, $col) {
                    $table->unsignedBigInteger($col)->nullable();
                    $table->index($col, "idx_{$name}_{$col}");
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $name) {
            if (! Schema::hasTable($name)) {
                continue;
            }
            foreach (['updated_by', 'deleted_by', 'created_by'] as $col) {
                // users.created_by predates this migration and is owned by the users migration.
                if (($name === 'users' && $col === 'created_by') || ! Schema::hasColumn($name, $col)) {
                    continue;
                }
                Schema::table($name, function (Blueprint $table) use ($name, $col) {
                    $table->dropIndex("idx_{$name}_{$col}");
                    $table->dropColumn($col);
                });
            }
        }
    }
};
