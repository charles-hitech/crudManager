<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COMMENT = 'system-level role (Super Admin, Developer): only system users can see or assign it';

    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'is_system_user')) {
            return;
        }
        Schema::table('roles', function (Blueprint $table) {
            $table->boolean('is_system_user')->default(false)->comment(self::COMMENT)->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('roles', 'is_system_user')) {
            return;
        }
        Schema::table('roles', function (Blueprint $table) {
            $table->boolean('is_system_user')->default(false)->comment('')->change();
        });
    }
};
