<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A super admin must allow the master password (PIN) for a user before that user can set one in My Profile.
 * Users who already have a PIN stay allowed, so nobody is locked out by this change (super admins are always allowed in code).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'can_use_master_pin')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('can_use_master_pin')->default(false);
            });
            DB::table('users')->whereNotNull('master_password')->where('master_password', '!=', '')->update(['can_use_master_pin' => 1]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'can_use_master_pin')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('can_use_master_pin');
            });
        }
    }
};
