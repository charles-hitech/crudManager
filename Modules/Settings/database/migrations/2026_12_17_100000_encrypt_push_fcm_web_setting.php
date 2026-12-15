<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One-time: the Firebase web app config (apiKey, appId, VAPID key...) was saved as plain JSON. It is now stored encrypted
 * (App\Support\PushSettings::saveFcm), so encrypt a value that is still plain. Safe to repeat.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_settings')) {
            return;
        }
        foreach (DB::table('app_settings')->where('setting_key', 'push_fcm_web')->get(['id', 'setting_value']) as $row) {
            $value = (string) $row->setting_value;
            if ($value === '') {
                continue;
            }
            try {
                Crypt::decryptString($value);
            } catch (\Throwable) {
                DB::table('app_settings')->where('id', $row->id)->update(['setting_value' => Crypt::encryptString($value)]);
            }
        }
        Cache::forget('push.settings');
    }

    public function down(): void {}
};
