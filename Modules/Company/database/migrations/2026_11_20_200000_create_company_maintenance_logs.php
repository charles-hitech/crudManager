<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * History of maintenance (down / up): one row per down period.
 * company_id NULL = the "Down all companies" switch. up_at stays NULL while the period is still open.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_maintenance_logs')) {
            return;
        }

        Schema::create('company_maintenance_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable()->comment('NULL = all companies');
            $t->timestamp('down_at')->comment('when it went down');
            $t->timestamp('down_until')->nullable()->comment('planned auto up time (latest); NULL = manual up');
            $t->string('message', 500)->nullable();
            $t->unsignedBigInteger('down_by')->nullable();
            $t->string('down_by_name', 150)->nullable();
            $t->timestamp('up_at')->nullable()->comment('when it came back up; NULL = still down');
            $t->string('up_type', 10)->nullable()->comment('manual | auto | replaced');
            $t->unsignedBigInteger('up_by')->nullable();
            $t->string('up_by_name', 150)->nullable();
            $t->timestamps();

            $t->index(['company_id', 'up_at']);
        });

        // Companies that are already down get an open period, so bringing them up later is recorded too.
        foreach (DB::table('companies')->where('is_down', true)->get(['id', 'down_at', 'down_until', 'down_message']) as $c) {
            DB::table('company_maintenance_logs')->insert([
                'company_id' => $c->id, 'down_at' => $c->down_at ?? now(), 'down_until' => $c->down_until,
                'message' => $c->down_message, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_maintenance_logs');
    }
};
