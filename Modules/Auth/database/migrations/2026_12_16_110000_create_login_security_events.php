<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Login Security menu: one row per unauthorized sign-in, lock, block and unblock (with browser details), and hit counters
 * on the blacklist rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('login_security_events')) {
            Schema::create('login_security_events', function (Blueprint $table) {
                $table->id();
                $table->string('event', 30)->index();
                $table->string('ip', 45)->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('username_typed', 80)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->string('browser', 40)->nullable();
                $table->string('os', 40)->nullable();
                $table->string('device', 20)->nullable();
                $table->string('accept_language', 60)->nullable();
                $table->string('path', 120)->nullable();
                $table->unsignedInteger('strikes')->nullable();
                $table->unsignedInteger('lock_seconds')->nullable();
                $table->string('actor', 80)->nullable();
                $table->string('note', 160)->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }

        if (Schema::hasTable('login_ip_strikes') && ! Schema::hasColumn('login_ip_strikes', 'blocked_hits')) {
            Schema::table('login_ip_strikes', function (Blueprint $table) {
                $table->unsignedBigInteger('blocked_hits')->default(0);
                $table->timestamp('last_seen_at')->nullable();
                $table->string('blocked_by', 80)->nullable();
                $table->string('last_user_agent', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('login_security_events');
        if (Schema::hasColumn('login_ip_strikes', 'blocked_hits')) {
            Schema::table('login_ip_strikes', function (Blueprint $table) {
                $table->dropColumn(['blocked_hits', 'last_seen_at', 'blocked_by', 'last_user_agent']);
            });
        }
    }
};
