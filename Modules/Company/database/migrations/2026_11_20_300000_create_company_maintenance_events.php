<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Maintenance history as an event log: every action (down, time changed, message changed, up) is its own row.
 * Replaces company_maintenance_logs (one row per down period), which only existed for a day.
 * company_id NULL = the "Down all companies" switch.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('company_maintenance_events')) {
            Schema::create('company_maintenance_events', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->nullable()->comment('NULL = all companies');
                $t->string('event', 20)->comment('down | time_changed | message_changed | up_manual | up_auto');
                $t->timestamp('at')->comment('when it happened');
                $t->unsignedBigInteger('by_id')->nullable();
                $t->string('by_name', 150)->nullable()->comment('NULL for an automatic up');
                $t->timestamp('old_until')->nullable();
                $t->timestamp('new_until')->nullable();
                $t->string('old_message', 500)->nullable();
                $t->string('new_message', 500)->nullable();
                $t->unsignedInteger('duration_seconds')->nullable()->comment('up events: how long it was down');
                $t->timestamps();

                $t->index(['company_id', 'id']);
            });
        }

        // Companies that are down right now get a "down" event, so bringing them up later has a start to measure from.
        foreach (DB::table('companies')->where('is_down', true)->get(['id', 'down_at', 'down_until', 'down_message']) as $c) {
            DB::table('company_maintenance_events')->insert([
                'company_id' => $c->id, 'event' => 'down', 'at' => $c->down_at ?? now(), 'new_until' => $c->down_until,
                'new_message' => $c->down_message, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Schema::dropIfExists('company_maintenance_logs');
    }

    public function down(): void
    {
        Schema::dropIfExists('company_maintenance_events');
    }
};
