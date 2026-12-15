<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sign-in IP whitelist: a JSON list of IPs / CIDR ranges a user may sign in from. NULL or empty = from anywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'allowed_ips')) {
            Schema::table('users', function (Blueprint $table) {
                $table->text('allowed_ips')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('allowed_ips');
        });
    }
};
