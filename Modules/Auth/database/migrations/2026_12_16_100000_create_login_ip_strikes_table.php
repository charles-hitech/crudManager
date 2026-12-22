<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Consecutive wrong sign-ins per IP (reset by a successful sign-in) and the permanent IP blacklist (blocked_at set).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('login_ip_strikes')) {
            Schema::create('login_ip_strikes', function (Blueprint $table) {
                $table->id();
                $table->string('ip', 45)->unique();
                $table->unsignedInteger('strikes')->default(0);
                $table->timestamp('last_failed_at')->nullable();
                $table->timestamp('blocked_at')->nullable()->index();
                $table->string('reason', 120)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('login_ip_strikes');
    }
};
