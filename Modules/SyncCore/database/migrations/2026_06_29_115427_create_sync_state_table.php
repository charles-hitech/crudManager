<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_state', function (Blueprint $table) {
            $table->id();
            $table->string('mode', 20)->default('demo');
            $table->string('entity_type', 50);
            $table->enum('direction', ['erply_pull']);
            $table->dateTime('last_sync_at')->nullable();
            $table->string('last_successful_id')->nullable();
            $table->integer('records_synced')->default(0);
            $table->timestamp('updated_at')->useCurrentOnUpdate()->useCurrent();

            $table->unique(['entity_type', 'direction', 'mode'], 'uq_entity_direction_mode');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_state');
    }
};
