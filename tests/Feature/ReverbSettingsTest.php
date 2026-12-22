<?php

namespace Tests\Feature;

use App\Support\ReverbProcess;
use App\Support\ReverbSettings;
use App\Support\SecretCrypt;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Reverb settings saved in the database override the .env values at runtime (no DB writes here: the cache is seeded). */
class ReverbSettingsTest extends TestCase
{
    protected function tearDown(): void
    {
        Cache::forget('reverb.settings');
        parent::tearDown();
    }

    public function test_database_settings_override_config_and_decrypt_the_secret(): void
    {
        config(['broadcasting.default' => 'log']);
        Cache::forever('reverb.settings', [
            'reverb_app_id' => '42', 'reverb_app_key' => 'pubkey', 'reverb_app_secret' => SecretCrypt::encrypt('s3cret'),
            'reverb_host' => '10.0.0.5', 'reverb_port' => '9000', 'reverb_scheme' => 'http',
            'reverb_public_host' => 'example.com', 'reverb_public_port' => '443', 'reverb_public_scheme' => 'https',
        ]);

        ReverbSettings::apply();

        $this->assertSame('reverb', config('broadcasting.default'));
        $this->assertSame('pubkey', config('broadcasting.connections.reverb.key'));
        $this->assertSame('s3cret', config('broadcasting.connections.reverb.secret'));
        $this->assertSame('10.0.0.5', config('broadcasting.connections.reverb.options.host'));
        $this->assertSame(9000, config('broadcasting.connections.reverb.options.port'));
        $this->assertSame('s3cret', config('reverb.apps.apps.0.secret'));
    }

    public function test_browser_config_never_contains_the_secret(): void
    {
        Cache::forever('reverb.settings', [
            'reverb_app_id' => '1', 'reverb_app_key' => 'pubkey', 'reverb_app_secret' => SecretCrypt::encrypt('s3cret'),
            'reverb_host' => '127.0.0.1', 'reverb_port' => '8080', 'reverb_scheme' => 'http',
            'reverb_public_host' => 'example.com', 'reverb_public_port' => '443', 'reverb_public_scheme' => 'https',
        ]);
        ReverbSettings::apply();

        $client = ReverbSettings::client();

        $this->assertSame(['key' => 'pubkey', 'host' => 'example.com', 'port' => 443, 'scheme' => 'https'], $client);
        $this->assertStringNotContainsString('s3cret', json_encode($client));
        $this->assertArrayNotHasKey('app_secret', ReverbSettings::form());
    }

    public function test_without_a_saved_key_nothing_is_overridden(): void
    {
        config(['broadcasting.default' => 'log']);
        Cache::forever('reverb.settings', []);

        ReverbSettings::apply();

        $this->assertSame('log', config('broadcasting.default'));
    }

    public function test_stop_signal_is_the_same_cache_key_reverb_restart_uses(): void
    {
        Cache::forget('laravel:reverb:restart');

        ReverbProcess::signalRestart();

        $this->assertNotNull(Cache::get('laravel:reverb:restart'));
        Cache::forget('laravel:reverb:restart');
    }

    public function test_child_process_gets_an_explicit_environment_without_request_only_variables(): void
    {
        $_SERVER['HTTP_X_PROBE'] = 'secret-header';
        $m = new \ReflectionMethod(ReverbProcess::class, 'childEnv');
        $m->setAccessible(true);

        $env = $m->invoke(null);

        $this->assertNotEmpty(array_filter($env, 'is_string'), 'real environment is passed explicitly');
        $this->assertFalse($env['HTTP_X_PROBE'], 'request-only variables are not handed on');
        unset($_SERVER['HTTP_X_PROBE']);
    }

    public function test_loopback_server_address_always_uses_plain_http(): void
    {
        $this->assertSame('http', ReverbSettings::serverScheme('127.0.0.1', 'https'));
        $this->assertSame('http', ReverbSettings::serverScheme('localhost', 'https'));
        $this->assertSame('https', ReverbSettings::serverScheme('reverb.example.com', 'https'));

        Cache::forever('reverb.settings', ['reverb_app_key' => 'k', 'reverb_app_secret' => '', 'reverb_host' => '127.0.0.1', 'reverb_port' => '8080', 'reverb_scheme' => 'https']);
        ReverbSettings::apply();
        $this->assertSame('http', config('broadcasting.connections.reverb.options.scheme'));
        $this->assertFalse(config('broadcasting.connections.reverb.options.useTLS'));
    }
}
