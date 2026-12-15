<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('email')->unique('uq_email');
            $table->string('password')->comment('bcrypt hash');
            $table->enum('role', ['user', 'admin', 'superadmin'])->default('user');
            $table->boolean('is_active')->default(true);
            $table->string('remember_token', 100)->nullable();
            $table->string('password_reset_token', 100)->nullable();
            $table->dateTime('password_reset_expires')->nullable();
            $table->dateTime('last_login_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('role', 'idx_role');
            $table->index('is_active', 'idx_is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
