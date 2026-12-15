<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per custom notification sent from Settings > Notifications > Send (the list with details and pages). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('push_broadcasts')) {
            return;
        }
        Schema::create('push_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->string('title', 80);
            $table->string('body', 300);
            $table->string('url', 300)->nullable();
            $table->string('audience', 10); // all | roles | users
            $table->json('roles')->nullable();
            $table->json('user_ids')->nullable();
            $table->unsignedInteger('recipients_count')->default(0);
            $table->unsignedInteger('devices_count')->default(0);
            $table->unsignedInteger('delivered')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->boolean('queued')->default(false);
            $table->string('provider', 30)->nullable();
            $table->text('error')->nullable();
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->string('sent_by_name', 120)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_broadcasts');
    }
};
