<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * roles.is_system_user marks roles that belong to system users (Super Admin, Developer).
 * Only users on such a role can see or manage those roles and the users on them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'is_system_user')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->boolean('is_system_user')->default(false)->after('is_super')->comment('system-level role (Super Admin, Developer): only system users can see or assign it');
            });
        }

        DB::table('roles')->whereNull('company_id')->whereIn('slug', ['superadmin', 'developer'])->update(['is_system_user' => true]);
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('is_system_user');
        });
    }
};
