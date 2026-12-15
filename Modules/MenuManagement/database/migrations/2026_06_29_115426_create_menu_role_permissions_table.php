<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_role_permissions', function (Blueprint $table) {
            $table->id();
            $table->string('menu_key', 60);
            $table->enum('role', ['user', 'admin', 'superadmin']);
            $table->enum('access_level', ['read', 'write'])->default('write');

            $table->unique(['menu_key', 'role'], 'uq_menu_role');
            $table->index('role', 'idx_role');
            $table->foreign('menu_key', 'fk_mrp_menu_key')
                ->references('menu_key')->on('menu_items')
                ->cascadeOnDelete()->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_role_permissions');
    }
};
