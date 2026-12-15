<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Deleting a notification is a soft delete: it keeps who deleted it and when (still purged with the 30 day cleanup). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_notifications') || Schema::hasColumn('app_notifications', 'deleted_at')) {
            return;
        }
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->timestamp('deleted_at')->nullable()->after('read_at');
            $table->unsignedBigInteger('deleted_by')->nullable()->after('deleted_at');
            $table->index(['user_id', 'deleted_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('app_notifications', 'deleted_at')) {
            Schema::table('app_notifications', function (Blueprint $table) {
                $table->dropIndex(['user_id', 'deleted_at']);
                $table->dropColumn(['deleted_at', 'deleted_by']);
            });
        }
    }
};
