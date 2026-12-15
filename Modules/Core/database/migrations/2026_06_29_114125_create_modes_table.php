<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modes', function (Blueprint $table) {
            $table->id();
            $table->string('name', 20)->unique();
            $table->string('label', 50);
            $table->boolean('is_active')->default(false)->comment('Which mode the UI is showing');
            $table->boolean('cron_enabled')->default(false)->comment('Whether the cron runs for this mode');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modes');
    }
};
