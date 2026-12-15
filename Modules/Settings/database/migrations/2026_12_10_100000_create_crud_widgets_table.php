<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings -> CRUD Builder (super admin only): a saved "CRUD widget" is a table + how to show / edit it
 * (column types, status badge, conditions, Erply pull / Shopify push). Access is decided in code
 * (MenuAccessService::SUPER_ONLY), so no role permission rows are stored.
 */
return new class extends Migration
{
    private const KEY = 'settings-crud-builder';

    public function up(): void
    {
        if (! Schema::hasTable('crud_widgets')) {
            Schema::create('crud_widgets', function (Blueprint $t) {
                $t->id();
                $t->string('slug', 80)->unique();
                $t->string('title', 150);
                $t->string('table_name', 120);
                $t->string('primary_key', 80)->default('id');
                $t->json('config');
                $t->boolean('is_active')->default(true);
                $t->unsignedSmallInteger('per_page')->default(25);
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
            });
        }

        if (! DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            DB::table('menu_items')->insert([
                'menu_key' => self::KEY, 'label' => 'CRUD Builder', 'description' => 'Build a list / add / edit / delete screen for a database table from the UI (super admin only)',
                'icon' => 'table', 'route' => '/settings/crud-builder', 'section' => 'Setting', 'sort_order' => 361,
                'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('menu_role_permissions')->where('menu_key', self::KEY)->where('role', '!=', 'superadmin')->delete();
    }

    public function down(): void
    {
        DB::table('menu_role_permissions')->where('menu_key', self::KEY)->delete();
        DB::table('menu_items')->where('menu_key', self::KEY)->delete();
        Schema::dropIfExists('crud_widgets');
    }
};
