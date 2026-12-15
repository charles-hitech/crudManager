<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_log', function (Blueprint $table) {
            $table->id();
            $table->string('mode', 20)->default('demo');
            $table->enum('direction', ['erply_pull']);
            $table->string('entity_type', 50)->comment('invoice, payment, credit_note, customer, bill, refund');
            $table->string('erply_entity_id', 100)->nullable();
            $table->enum('status', ['success', 'failed', 'pending', 'skipped'])->default('pending');
            $table->text('error_message')->nullable();
            $table->json('request_data')->nullable();
            $table->json('response_data')->nullable();
            $table->integer('retry_count')->default(0);
            $table->timestamp('synced_at')->useCurrent();

            $table->index('mode', 'idx_mode');
            $table->index('direction', 'idx_direction');
            $table->index('entity_type', 'idx_entity_type');
            $table->index('status', 'idx_status');
            $table->index('erply_entity_id', 'idx_erply_entity');
            $table->index('synced_at', 'idx_synced_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_log');
    }
};
