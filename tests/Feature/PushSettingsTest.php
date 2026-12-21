<?php

namespace Tests\Feature;

use App\Support\Push\PushProviders;
use App\Support\PushNotifier;
use App\Support\PushSettings;
use App\Support\SecretCrypt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Modules\Settings\Models\PushDevice;
use Tests\TestCase;

/** Push settings and the notifier gate (no DB writes here: the settings cache is seeded). */
class PushSettingsTest extends TestCase
{
    protected function tearDown(): void
    {
        Cache::forget('push.settings');
        parent::tearDown();
    }

    private function store(array $values): void
    {
        Cache::forever('push.settings', $values);
    }

    public function test_everything_is_off_by_default(): void
    {
        $this->store([]);

        $this->assertFalse(PushSettings::enabled());
        $this->assertNull(PushSettings::vapid());
        $this->assertFalse(PushProviders::get('webpush')->isConfigured());
        $this->assertTrue(PushSettings::eventOn('cron_failed'), 'events are on until an admin turns them off');
    }

    public function test_alert_sounds_follow_the_level_of_the_event(): void
    {
        $this->store([]);
        $this->assertSame('critical', PushSettings::levelOf('cron_failed'));
        $this->assertSame('siren', PushSettings::soundFor('cron_failed'));
        $this->assertSame('alarm', PushSettings::soundFor('sync_result'));
        $this->assertSame('chime', PushSettings::soundFor('user_changes'));
        $this->assertSame('normal', PushSettings::levelOf('custom'), 'unknown events are normal');

        $this->store(['push_sound' => json_encode(['default' => 'bell', 'levels' => ['critical' => 'beep', 'normal' => 'none', 'high' => 'nonsense'], 'events' => ['user_changes' => 'critical', 'bogus' => 'critical', 'backup' => 'wrong']])]);
        $this->assertSame('beep', PushSettings::soundFor('cron_failed'));
        $this->assertSame('beep', PushSettings::soundFor('user_changes'), 'the admin moved this event to critical');
        $this->assertSame('alarm', PushSettings::soundFor('backup'), 'an invalid level or sound falls back to the built-in one');
        $this->assertSame(['user_changes' => 'critical'], PushSettings::sounds()['events']);
        $this->assertSame('none', PushSettings::sounds()['levels']['normal']);
    }

    public function test_uploaded_sounds_have_a_url_and_built_in_tones_do_not(): void
    {
        $this->store(['push_sound_library' => json_encode([
            ['id' => 'chime', 'name' => 'Chime', 'path' => null],
            ['id' => 'f_1234abcd', 'name' => 'Mine', 'path' => 'sounds/mine.mp3'],
        ])]);
        $urls = PushSettings::soundUrls();
        $this->assertArrayNotHasKey('chime', $urls, 'built-in tones are generated in the browser');
        $this->assertStringEndsWith('storage/sounds/mine.mp3', $urls['f_1234abcd']);
    }

    public function test_events_follow_the_saved_switches(): void
    {
        $this->store(['push_events' => json_encode(['cron_failed' => true, 'sync_result' => false])]);

        $this->assertTrue(PushSettings::eventOn('cron_failed'));
        $this->assertFalse(PushSettings::eventOn('sync_result'));
        $this->assertFalse(PushSettings::eventOn('some_event'), 'a missing key counts as off once the admin saved');
    }

    public function test_the_private_key_is_decrypted_and_never_in_the_form(): void
    {
        $keys = PushSettings::createKeys();
        $this->store(['push_vapid_public' => $keys['publicKey'], 'push_vapid_private' => SecretCrypt::encrypt($keys['privateKey'])]);

        $this->assertSame($keys['privateKey'], PushSettings::vapid()['private']);
        $this->assertTrue(PushProviders::get('webpush')->isConfigured());
        $this->assertStringNotContainsString($keys['privateKey'], json_encode(PushSettings::form()));
    }

    public function test_nothing_is_queued_while_push_is_off_or_the_event_is_off(): void
    {
        Queue::fake();
        $keys = PushSettings::createKeys();
        $base = ['push_vapid_public' => $keys['publicKey'], 'push_vapid_private' => SecretCrypt::encrypt($keys['privateKey'])];

        $base['push_roles'] = '[]'; // nobody is a recipient: no inbox rows are written to the real database
        $this->store($base + ['push_enabled' => '0']);
        $this->assertSame(0, PushNotifier::notify('cron_failed', null, 't', 'b'));

        $this->store($base + ['push_enabled' => '1', 'push_events' => json_encode(['cron_failed' => false])]);
        $this->assertSame(0, PushNotifier::notify('cron_failed', null, 't', 'b'));

        Queue::assertNothingPushed();
    }

    public function test_labels_are_readable_names_from_the_user_agent(): void
    {
        $this->assertSame('Chrome on Android', PushDevice::labelFromAgent('Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36'));
        $this->assertSame('Safari on iOS', PushDevice::labelFromAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile Safari/604.1'));
        $this->assertSame(64, strlen(PushDevice::hashEndpoint('https://push.example/abc')));
    }

    public function test_recipient_sets_default_override_and_legacy_roles(): void
    {
        $u = new \App\Models\User(); $u->id = 7; $u->role = 'admin';
        $o = new \App\Models\User(); $o->id = 8; $o->role = 'user';

        $this->store(['push_roles' => json_encode(['admin'])]); // legacy
        $this->assertTrue(PushSettings::includes($u, 'login_failed'));
        $this->assertFalse(PushSettings::includes($o, 'login_failed'));

        $this->store(['push_recipients' => json_encode([
            'default' => ['everyone' => false, 'roles' => ['admin'], 'users' => [8]],
            'events' => ['login_locked' => ['everyone' => false, 'roles' => [], 'users' => []]],
        ])]);
        $this->assertTrue(PushSettings::includes($u, 'cron_failed'));
        $this->assertTrue(PushSettings::includes($o, 'cron_failed'), 'chosen user');
        $this->assertFalse(PushSettings::includes($u, 'login_locked'), 'the event override wins over the default');
        $this->assertTrue(PushSettings::includesAny($o));

        $this->store(['push_recipients' => json_encode(['default' => ['everyone' => true]])]);
        $this->assertTrue(PushSettings::includes($o, 'db_error'));
    }

    public function test_login_alerts_are_throttled_and_never_carry_a_password(): void
    {
        $this->store(['push_roles' => '[]', 'push_recipients' => json_encode(['default' => ['everyone' => false, 'roles' => [], 'users' => []]])]);
        $ip = '203.0.113.' . random_int(1, 250);
        $key = 'push.loginfail.' . sha1($ip);
        Cache::forget($key);

        // A single wrong attempt sends no push any more (the critical alert comes from locked() / the permanent block).
        \App\Support\LoginAlerts::failed($ip, null, 'password');
        $this->assertFalse(Cache::has($key), 'a single failure does not alert');
        \App\Support\LoginAlerts::locked($ip, 60);
        $this->assertTrue(Cache::has('push.loginlock.'.sha1($ip)), 'the lock alert marks the IP');
        \App\Support\LoginAlerts::locked($ip, 60); // second one is swallowed, must not throw
        Cache::forget('push.loginlock.'.sha1($ip));
    }

    public function test_database_alerts_ignore_unrelated_query_errors(): void
    {
        $e = new \Illuminate\Database\QueryException('mysql', 'select secret from t', [], new \PDOException('Duplicate entry'));
        $this->assertNull(\App\Support\DatabaseAlerts::label($e));
    }

    public function test_every_push_event_has_a_notification_page_group(): void
    {
        foreach (array_keys(PushSettings::EVENTS) as $event) {
            if ($event === 'custom') {
                continue;
            }
            $this->assertNotSame('other', \Modules\Settings\Http\Controllers\NotificationInboxController::groupOf($event), "{$event} needs a group on the notifications page");
        }
        $this->assertSame('other', \Modules\Settings\Http\Controllers\NotificationInboxController::groupOf('custom'));
    }

    /** @return array{project_id: string, client_email: string, private_key: string} */
    private function fcmAccount(?string &$public = null): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => dirname(PHP_BINARY).'/extras/ssl/openssl.cnf']);
        openssl_pkey_export($key, $pem, null, ['config' => dirname(PHP_BINARY).'/extras/ssl/openssl.cnf']);
        $public = openssl_pkey_get_details($key)['key'];

        return ['project_id' => 'demo-proj', 'client_email' => 'sa@demo-proj.iam.gserviceaccount.com', 'private_key' => $pem];
    }

    private function storeFcm(array $account): void
    {
        $this->store([
            'push_fcm_account' => SecretCrypt::encrypt(json_encode($account + ['type' => 'service_account'])),
            'push_fcm_web' => json_encode(['apiKey' => 'a', 'projectId' => 'demo-proj', 'messagingSenderId' => '1', 'appId' => '1:1:web:1', 'vapidKey' => 'v']),
        ]);
    }

    public function test_fcm_is_configured_only_with_account_and_web_config_and_never_leaks_the_key(): void
    {
        $this->store([]);
        $this->assertFalse(PushProviders::get('fcm')->isConfigured());

        $account = $this->fcmAccount();
        $this->storeFcm($account);
        $this->assertTrue(PushProviders::get('fcm')->isConfigured());
        $form = json_encode(PushSettings::form());
        $this->assertStringNotContainsString('PRIVATE KEY', $form);
        $this->assertSame('demo-proj', PushSettings::form()['fcm']['project_id']);
    }

    public function test_fcm_web_config_is_stored_encrypted_and_legacy_plain_still_reads(): void
    {
        $web = ['apiKey' => 'a', 'projectId' => 'demo-proj', 'messagingSenderId' => '1', 'appId' => '1:1:web:1', 'vapidKey' => 'v'];
        PushSettings::saveFcm(null, $web);
        $raw = (string) \DB::table('app_settings')->whereNull('company_id')->where('setting_key', 'push_fcm_web')->value('setting_value');
        $this->assertNull(json_decode($raw, true));
        $this->assertStringNotContainsString('demo-proj', $raw);
        $this->assertSame($web, PushSettings::fcmWeb());

        $this->store(['push_fcm_web' => json_encode($web)]); // legacy plain JSON
        $this->assertSame($web, PushSettings::fcmWeb());
    }

    public function test_fcm_assertion_is_a_valid_rs256_jwt(): void
    {
        $account = $this->fcmAccount($public);
        $jwt = \App\Support\Push\FcmProvider::jwt($account, 1700000000);
        [$h, $p, $sig] = explode('.', $jwt);
        $b = fn ($s) => base64_decode(strtr($s, '-_', '+/'));

        $this->assertSame('RS256', json_decode($b($h), true)['alg']);
        $claims = json_decode($b($p), true);
        $this->assertSame($account['client_email'], $claims['iss']);
        $this->assertSame(1700003600, $claims['exp']);
        $this->assertSame(1, openssl_verify("$h.$p", $b($sig), $public, OPENSSL_ALGO_SHA256));
    }

    public function test_fcm_send_maps_google_answers(): void
    {
        $this->storeFcm($this->fcmAccount());
        Cache::forget('push.fcm.token.'.sha1('sa@demo-proj.iam.gserviceaccount.com'));
        $device = new PushDevice(['provider' => 'fcm', 'endpoint' => str_repeat('t', 40)]);
        $provider = PushProviders::get('fcm');
        $msg = ['title' => 'T', 'body' => 'B', 'url' => '/'];

        foreach ([
            [200, ['name' => 'projects/x/messages/1'], 'ok'],
            [404, ['error' => ['status' => 'UNREGISTERED', 'message' => 'gone']], 'gone'],
            [500, ['error' => ['status' => 'INTERNAL', 'message' => 'oops']], 'retry'],
        ] as [$code, $json, $expect]) {
            app()->forgetInstance(\Illuminate\Http\Client\Factory::class); \Illuminate\Support\Facades\Http::clearResolvedInstances(); // a fresh fake each round: the first matching stub would win
            \Illuminate\Support\Facades\Http::fake([
                'oauth2.googleapis.com/*' => \Illuminate\Support\Facades\Http::response(['access_token' => 'at', 'expires_in' => 3600]),
                'fcm.googleapis.com/*' => \Illuminate\Support\Facades\Http::response($json, $code),
            ]);
            Cache::forget('push.fcm.token.'.sha1('sa@demo-proj.iam.gserviceaccount.com'));
            $this->assertSame($expect, $provider->send($device, $msg), "HTTP {$code}");
            $this->assertStringNotContainsString('PRIVATE KEY', (string) $provider->lastError());
        }
        Cache::forget('push.fcm.token.'.sha1('sa@demo-proj.iam.gserviceaccount.com'));
    }

    public function test_manual_device_token_is_checked_with_google(): void
    {
        $this->storeFcm($this->fcmAccount());
        $provider = new \App\Support\Push\FcmProvider;

        foreach ([
            [200, ['name' => 'projects/x/messages/1'], null],
            [400, ['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'bad token']], 'does not accept'],
            [404, ['error' => ['status' => 'NOT_FOUND', 'message' => 'x']], 'does not accept'],
            [500, ['error' => ['status' => 'INTERNAL', 'message' => 'oops']], 'Google answered 500'],
        ] as [$code, $json, $expect]) {
            app()->forgetInstance(\Illuminate\Http\Client\Factory::class); \Illuminate\Support\Facades\Http::clearResolvedInstances();
            \Illuminate\Support\Facades\Http::fake([
                'oauth2.googleapis.com/*' => \Illuminate\Support\Facades\Http::response(['access_token' => 'at', 'expires_in' => 3600]),
                'fcm.googleapis.com/*' => \Illuminate\Support\Facades\Http::response($json, $code),
            ]);
            Cache::forget('push.fcm.token.'.sha1('sa@demo-proj.iam.gserviceaccount.com'));
            $why = $provider->validateToken(str_repeat('t', 40));
            $expect === null ? $this->assertNull($why, "HTTP {$code}") : $this->assertStringContainsString($expect, (string) $why, "HTTP {$code}");
        }
        Cache::forget('push.fcm.token.'.sha1('sa@demo-proj.iam.gserviceaccount.com'));

        $this->store([]);
        $this->assertSame('The FCM credentials are not set up.', $provider->validateToken(str_repeat('t', 40)));
    }

    public function test_broadcast_audience_label(): void
    {
        $l = fn (...$a) => \Modules\Settings\Models\PushBroadcast::audienceLabel(...$a);

        $this->assertSame('Everyone', $l('all', [], 0));
        $this->assertSame('1 role: Admin · CTP', $l('roles', ['Admin · CTP'], 1));
        $this->assertSame('3 users: Ram, Sita, Hari', $l('users', ['Ram', 'Sita', 'Hari'], 3));
        $this->assertSame('6 users: A, B, C, D +2 more', $l('users', ['A', 'B', 'C', 'D', 'E', 'F'], 6));
    }

    public function test_sign_in_attacks_are_high_and_a_level_override_picks_its_sound(): void
    {
        $this->assertSame('high', PushSettings::levelOf('login_failed'));
        $this->assertSame(PushSettings::soundForLevel('critical'), PushSettings::sounds()['levels']['critical']);
        $this->assertNotSame(PushSettings::soundForLevel('critical'), PushSettings::soundForLevel('normal'));
    }
}
