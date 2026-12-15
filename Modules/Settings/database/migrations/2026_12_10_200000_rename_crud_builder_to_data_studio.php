<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Settings\Models\CrudWidget;
use Modules\Settings\Services\DataScreenMenu;

/**
 * CRUD Builder becomes "Data Studio", and every saved screen gets its own Menu Management row
 * (menu_items.is_custom marks the rows Menu Management may delete; crud_widgets.menu_key links back).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('menu_items', 'is_custom')) {
            Schema::table('menu_items', fn (Blueprint $t) => $t->boolean('is_custom')->default(false)->after('requires_setting'));
        }
        if (! Schema::hasColumn('crud_widgets', 'menu_key')) {
            Schema::table('crud_widgets', fn (Blueprint $t) => $t->string('menu_key', 60)->nullable()->unique()->after('slug'));
        }

        // The builder's own menu row (FKs cascade the key change; no role rows exist for it).
        if (DB::table('menu_items')->where('menu_key', 'settings-crud-builder')->exists() && ! DB::table('menu_items')->where('menu_key', 'settings-data-studio')->exists()) {
            DB::table('menu_items')->where('menu_key', 'settings-crud-builder')->update([
                'menu_key' => 'settings-data-studio', 'label' => 'Data Studio', 'route' => '/settings/data-studio', 'icon' => 'database-gear',
                'description' => 'Turn a database table into a list / add / edit / delete screen with status, conditions and Erply / Shopify sync (super admin only)',
            ]);
        }

        // Screens saved before this change get their menu row now.
        foreach (CrudWidget::query()->whereNull('menu_key')->get() as $w) {
            DataScreenMenu::sync($w);
        }
    }

    public function down(): void
    {
        foreach (CrudWidget::query()->whereNotNull('menu_key')->get() as $w) {
            DataScreenMenu::remove($w->menu_key);
        }
        if (DB::table('menu_items')->where('menu_key', 'settings-data-studio')->exists()) {
            DB::table('menu_items')->where('menu_key', 'settings-data-studio')->update([
                'menu_key' => 'settings-crud-builder', 'label' => 'CRUD Builder', 'route' => '/settings/crud-builder', 'icon' => 'table',
            ]);
        }
        Schema::table('crud_widgets', function (Blueprint $t) {
            $t->dropUnique(['menu_key']);
            $t->dropColumn('menu_key');
        });
        Schema::table('menu_items', fn (Blueprint $t) => $t->dropColumn('is_custom'));
    }
};
