<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trusted IPs (single IP or CIDR range): never counted, locked or blacklisted by the sign-in protection ("unblock permanently").
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('login_trusted_ips')) {
            Schema::create('login_trusted_ips', function (Blueprint $table) {
                $table->id();
                $table->string('entry', 49)->unique();
                $table->string('note', 160)->nullable();
                $table->string('added_by', 80)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('login_trusted_ips');
    }
};
