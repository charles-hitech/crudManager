<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * users.is_system_user marks users who may see and assign system roles
 * (roles.is_system_user = 1, e.g. Super Admin, Developer). Kept in sync with the role by the User model.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'is_system_user')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_system_user')->default(false)->after('is_active')->comment('user on a system role (Super Admin, Developer): can see and assign system roles; synced from the role on save');
                $table->index('is_system_user', 'idx_users_is_system_user');
            });
        }

        DB::table('users')
            ->whereIn('role', DB::table('roles')->where('is_system_user', true)->select('slug'))
            ->update(['is_system_user' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('idx_users_is_system_user');
            $table->dropColumn('is_system_user');
        });
    }
};
