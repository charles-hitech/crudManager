<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_payloads', function (Blueprint $table) {
            $table->id();
            $table->string('mode', 20)->default('demo');
            $table->string('entity_type', 50)->comment('invoice, payment, credit_note, purchase_order, customer');
            $table->integer('entity_id')->nullable()->comment('Local DB id from erply_* tables');
            $table->integer('erply_id')->nullable()->comment('ERPLY entity ID for reference');
            $table->enum('direction', ['erply_fetch']);
            $table->string('api_endpoint')->nullable();
            $table->string('http_method', 10)->nullable();
            $table->json('payload')->nullable()->comment('Request body or response body');
            $table->integer('http_status')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['entity_type', 'entity_id'], 'idx_entity');
            $table->index(['entity_type', 'erply_id'], 'idx_erply_id');
            $table->index('direction', 'idx_direction');
            $table->index('created_at', 'idx_created');
            $table->index('mode', 'idx_mode');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_payloads');
    }
};
