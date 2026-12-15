<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sign-in history per user: used to spot a new device / network and to show "Recent sign-ins" in Profile. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_login_events')) {
            return;
        }
        Schema::create('user_login_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('device_hash', 64);
            $t->string('ip', 45)->nullable();
            $t->string('ip_net', 50)->nullable(); // /24 (IPv4) or /48 (IPv6) prefix, so a changing mobile IP is not "new"
            $t->string('label', 120)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->boolean('is_new_device')->default(false);
            $t->boolean('is_new_ip')->default(false);
            $t->string('status', 12)->default('ok'); // ok | pending | confirmed | denied
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'created_at']);
            $t->index(['user_id', 'device_hash']);
            $t->index(['user_id', 'ip_net']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_login_events');
    }
};
