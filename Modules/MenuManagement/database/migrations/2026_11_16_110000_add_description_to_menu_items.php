<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Adds a short, editable description to each menu item (shown in the top-menu dropdowns). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('menu_items', 'description')) {
            Schema::table('menu_items', function (Blueprint $table) {
                $table->string('description', 200)->nullable()->after('label');
            });
        }
    }

    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
