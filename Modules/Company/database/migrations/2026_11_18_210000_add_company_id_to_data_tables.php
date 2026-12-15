<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes every business table company-aware: adds an indexed company_id (FK to companies),
 * backfills existing rows with the Default Company, adds company+mode composite indexes
 * and rebuilds the mode-based unique keys so they are unique per company.
 */
return new class extends Migration
{
    /** Tables that get company_id. */
    private array $tables = [
        'settings', 'sync_log', 'sync_state', 'api_payloads', 'activity_log',
        'customer_mappings', 'supplier_mappings', 'product_mappings', 'product_recipe_components',
        'erply_invoices', 'erply_invoices_lines',
        'erply_payments',
        'erply_credit_notes', 'erply_credit_note_lines',
        'erply_purchase_orders', 'erply_purchase_order_lines',
        'erply_inventory_adjustments', 'erply_inventory_adjustment_lines',
    ];

    /** Unique keys that must include company_id: table => [index name => columns]. */
    private array $uniques = [
        'settings' => ['uq_setting_key_mode' => ['setting_key', 'mode']],
        'sync_state' => ['uq_entity_direction_mode' => ['entity_type', 'direction', 'mode']],
        'customer_mappings' => ['uq_erply_customer_mode' => ['erply_customer_id', 'mode']],
        'supplier_mappings' => ['uk_erply_supplier_mode' => ['erply_supplier_id', 'mode']],
        'product_mappings' => ['uk_erply_product_mode' => ['erply_product_id', 'mode']],
        'product_recipe_components' => ['uk_recipe_bundle_component' => ['mode', 'bundle_erply_id', 'component_erply_id']],
        'erply_invoices' => ['uk_erply_id_mode' => ['erply_id', 'mode']],
        'erply_payments' => ['uk_erply_id_mode' => ['erply_id', 'mode']],
        'erply_credit_notes' => ['uk_erply_id_mode' => ['erply_id', 'mode']],
        'erply_purchase_orders' => ['uk_erply_id_mode' => ['erply_id', 'mode']],
        'erply_inventory_adjustments' => ['uk_erply_adj_mode' => ['erply_id', 'adjustment_type', 'mode']],
    ];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'company_id')) {
                continue;
            }

            Schema::table($table, function (Blueprint $t) {
                $t->unsignedBigInteger('company_id')->nullable()->after('id');
            });
        }

        // Existing data belongs to the Default Company.
        $defaultId = DB::table('companies')->where('slug', 'default')->value('id') ?? DB::table('companies')->orderBy('id')->value('id');
        if ($defaultId) {
            foreach ($this->tables as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->whereNull('company_id')->update(['company_id' => $defaultId]);
                }
            }
        }

        foreach ($this->tables as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $hasMode = Schema::hasColumn($table, 'mode');

            Schema::table($table, function (Blueprint $t) use ($table, $hasMode) {
                $t->index('company_id', "idx_{$table}_company");
                if ($hasMode) {
                    $t->index(['company_id', 'mode'], "idx_{$table}_company_mode");
                }
                $t->foreign('company_id', "fk_{$table}_company")->references('id')->on('companies')->cascadeOnDelete();
            });

            // Extra composites for the common list / dashboard filters.
            Schema::table($table, function (Blueprint $t) use ($table, $hasMode) {
                if ($table === 'sync_log' && Schema::hasColumn($table, 'created_at')) {
                    $t->index(['company_id', 'mode', 'created_at'], 'idx_sync_log_company_mode_created');
                } elseif ($table === 'activity_log' && Schema::hasColumn($table, 'created_at')) {
                    $t->index(['company_id', 'created_at'], 'idx_activity_log_company_created');
                } elseif ($hasMode && Schema::hasColumn($table, 'is_deleted')) {
                    $t->index(['company_id', 'mode', 'is_deleted'], "idx_{$table}_company_mode_del");
                }
            });
        }

        // Unique keys become per company.
        foreach ($this->uniques as $table => $keys) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($keys as $name => $columns) {
                Schema::table($table, function (Blueprint $t) use ($name, $columns) {
                    $t->dropUnique($name);
                    $t->unique([...$columns, 'company_id'], $name);
                });
            }
        }

        // company_user: look up a user's companies quickly.
        if (Schema::hasTable('company_user')) {
            Schema::table('company_user', function (Blueprint $t) {
                $t->index('user_id', 'idx_company_user_user');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('company_user')) {
            Schema::table('company_user', fn (Blueprint $t) => $t->dropIndex('idx_company_user_user'));
        }

        foreach ($this->uniques as $table => $keys) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($keys as $name => $columns) {
                Schema::table($table, function (Blueprint $t) use ($name, $columns) {
                    $t->dropUnique($name);
                    $t->unique($columns, $name);
                });
            }
        }

        foreach ($this->tables as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'company_id')) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropForeign("fk_{$table}_company");
            });
            Schema::table($table, function (Blueprint $t) use ($table) {
                foreach (['company', 'company_mode', 'company_mode_del', 'company_mode_created', 'company_created'] as $suffix) {
                    $name = "idx_{$table}_{$suffix}";
                    if (Schema::hasIndex($table, $name)) {
                        $t->dropIndex($name);
                    }
                }
                foreach (['idx_sync_log_company_mode_created', 'idx_activity_log_company_created'] as $name) {
                    if (Schema::hasIndex($table, $name)) {
                        $t->dropIndex($name);
                    }
                }
                $t->dropColumn('company_id');
            });
        }
    }
};
