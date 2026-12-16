<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Login Security: every unauthorized sign-in (history), IPs blocked permanently after too many wrong attempts, and trusted IPs
 * that are never locked or blocked. Settings > General > Login protection sets the numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('login_security_events')) {
            Schema::create('login_security_events', function (Blueprint $t) {
                $t->id();
                $t->string('ip', 45);
                $t->string('kind', 12); // failed | locked | blocked | unblocked | trusted
                $t->string('step', 10)->nullable(); // password | ip | 2fa
                $t->string('username_tried', 80)->nullable(); // masked, or a real username
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('user_agent', 255)->nullable();
                $t->string('browser', 30)->nullable();
                $t->string('os', 30)->nullable();
                $t->string('device', 10)->nullable(); // desktop | mobile
                $t->unsignedInteger('attempt_no')->nullable();
                $t->unsignedInteger('lock_seconds')->nullable();
                $t->string('by', 80)->default('system');
                $t->timestamp('created_at')->useCurrent();
                $t->index(['ip', 'created_at']);
                $t->index(['kind', 'created_at']);
            });
        }
        if (! Schema::hasTable('blocked_ips')) {
            Schema::create('blocked_ips', function (Blueprint $t) {
                $t->id();
                $t->string('ip', 45)->unique();
                $t->string('reason', 255)->nullable();
                $t->unsignedInteger('attempts')->default(0);
                $t->string('user_agent', 255)->nullable();
                $t->string('blocked_by', 80)->default('system');
                $t->timestamp('blocked_at')->useCurrent();
            });
        }
        if (! Schema::hasTable('trusted_ips')) {
            Schema::create('trusted_ips', function (Blueprint $t) {
                $t->id();
                $t->string('ip', 45)->unique();
                $t->string('note', 255)->nullable();
                $t->string('added_by', 80)->default('system');
                $t->timestamp('created_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('trusted_ips');
        Schema::dropIfExists('blocked_ips');
        Schema::dropIfExists('login_security_events');
    }
};
