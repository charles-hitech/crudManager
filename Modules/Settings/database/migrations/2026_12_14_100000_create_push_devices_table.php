<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Push notifications: one row per browser / phone a user switched notifications on for (Web Push subscription),
 * and the Settings > Notifications tab as a menu item (super admin only, MenuAccessService::SUPER_ONLY, so no role permissions).
 */
return new class extends Migration
{
    private const KEY = 'settings-push';

    public function up(): void
    {
        if (! Schema::hasTable('push_devices')) {
            Schema::create('push_devices', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('provider', 30)->default('webpush');
                $table->char('endpoint_hash', 64)->unique();
                $table->text('endpoint');
                $table->string('p256dh', 255)->nullable();
                $table->string('auth', 255)->nullable();
                $table->string('label', 120)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->unsignedSmallInteger('failed_count')->default(0);
                $table->timestamps();
            });
        }

        if (! DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            DB::table('menu_items')->insert([
                'menu_key' => self::KEY, 'label' => 'Notifications', 'description' => 'Push notification providers, events, roles and devices',
                'icon' => 'bell', 'route' => '/settings/push', 'section' => 'Setting', 'sort_order' => 154,
                'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('menu_role_permissions')->where('menu_key', self::KEY)->delete();
        DB::table('menu_items')->where('menu_key', self::KEY)->delete();
        Schema::dropIfExists('push_devices');
    }
};
