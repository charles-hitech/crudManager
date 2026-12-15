<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COMMENT = 'user on a system role (Super Admin, Developer): can see and assign system roles; synced from the role on save';

    public function up(): void
    {
        if (! Schema::hasColumn('users', 'is_system_user')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_system_user')->default(false)->comment(self::COMMENT)->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'is_system_user')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_system_user')->default(false)->comment('')->change();
        });
    }
};
