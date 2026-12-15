<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->string('menu_key', 60)->comment('Unique page key matching $cp in layout.php');
            $table->string('label', 100);
            $table->string('icon', 60)->comment('Bootstrap Icon name without the bi- prefix');
            $table->string('route', 200)->comment('URL path after base_url, e.g. / or /invoices');
            $table->string('section', 60)->comment('Sidebar section heading: Overview|Sync|Reports|Administration');
            $table->smallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->string('requires_setting', 60)->nullable()->comment('settings.setting_key that must equal "1" to show this item (NULL = always show)');
            $table->timestamps();

            $table->unique('menu_key', 'uq_menu_key');
            $table->index('section', 'idx_section');
            $table->index('sort_order', 'idx_sort_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_items');
    }
};
