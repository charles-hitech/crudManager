<?php

namespace Tests\Feature;

use App\Support\Push\PushProviders;
use App\Support\Push\WebPushCrypto;
use App\Support\PushSettings;
use App\Support\SecretCrypt;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Settings\Models\PushDevice;
use Tests\TestCase;

/** WebPushProvider sends one encrypted VAPID request per device and maps the answer (no DB: settings come from the cache). */
class WebPushProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        Cache::forget('push.settings');
        parent::tearDown();
    }

    private function device(): PushDevice
    {
        $browser = WebPushCrypto::newKeyPair();

        return (new PushDevice)->forceFill([
            'endpoint' => 'https://push.example.test/send/abc123',
            'p256dh' => WebPushCrypto::b64($browser['public']),
            'auth' => WebPushCrypto::b64(random_bytes(16)),
        ]);
    }

    private function configure(): void
    {
        $keys = PushSettings::createKeys();
        Cache::forever('push.settings', ['push_vapid_public' => $keys['publicKey'], 'push_vapid_private' => SecretCrypt::encrypt($keys['privateKey'])]);
    }

    public function test_a_created_push_is_sent_encrypted_with_vapid_headers(): void
    {
        $this->configure();
        Http::fake(['push.example.test/*' => Http::response('', 201)]);
        $provider = PushProviders::get('webpush');

        $this->assertSame('ok', $provider->send($this->device(), ['title' => 'T', 'body' => 'B']));

        Http::assertSent(function (Request $r) {
            return $r->url() === 'https://push.example.test/send/abc123'
                && $r->method() === 'POST'
                && $r->hasHeader('Content-Encoding', 'aes128gcm')
                && $r->hasHeader('TTL', '3600')
                && $r->hasHeader('Urgency', 'high')
                && str_starts_with($r->header('Authorization')[0], 'vapid t=')
                && strlen($r->body()) === 16 + 4 + 1 + 65 + 2820 + 16;
        });
    }

    public function test_gone_and_retry_answers(): void
    {
        $this->configure();
        Http::fake(['push.example.test/*' => Http::sequence()->push('expired', 410)->push('', 404)->push('busy', 503)]);
        $provider = PushProviders::get('webpush');
        $device = $this->device();

        $this->assertSame('gone', $provider->send($device, ['t' => 1]));
        $this->assertStringContainsString('410', (string) $provider->lastError());
        $this->assertSame('gone', $provider->send($device, ['t' => 1]));
        $this->assertSame('retry', $provider->send($device, ['t' => 1]));
        $this->assertStringContainsString('503', (string) $provider->lastError());
    }

    public function test_a_broken_subscription_key_is_a_retry_with_a_reason_not_a_crash(): void
    {
        $this->configure();
        Http::fake();
        $device = $this->device()->forceFill(['p256dh' => 'not-a-key']);

        $provider = PushProviders::get('webpush');
        $this->assertSame('retry', $provider->send($device, ['t' => 1]));
        $this->assertNotEmpty($provider->lastError());
        Http::assertNothingSent();
    }
}
