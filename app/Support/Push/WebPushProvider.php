<?php

namespace App\Support\Push;

use App\Support\PushSettings;
use Illuminate\Support\Facades\Http;
use Modules\Settings\Models\PushDevice;

/**
 * Standard Web Push (VAPID): free, no account. The browser's own push service (Google for Chrome / Android,
 * Mozilla for Firefox, Apple for Safari) delivers the message. Needs the site on https (localhost is exempt).
 */
final class WebPushProvider implements PushProvider
{
    private ?string $lastError = null;

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    public function key(): string
    {
        return 'webpush';
    }

    public function label(): string
    {
        return 'Web Push (Google / browser)';
    }

    public function description(): string
    {
        return 'Free standard Web Push with your own VAPID keys. Works in Chrome, Edge, Firefox and Safari, on desktop and phones. No account needed.';
    }

    public function isConfigured(): bool
    {
        return PushSettings::vapid() !== null;
    }

    public function send(PushDevice $device, array $message): string
    {
        $this->lastError = null;
        $vapid = PushSettings::vapid();
        if (! $vapid) {
            $this->lastError = 'The keys are not set up.';

            return 'retry';
        }

        try {
            $body = WebPushCrypto::encrypt(
                json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                WebPushCrypto::unb64((string) $device->p256dh),
                WebPushCrypto::unb64((string) $device->auth),
            );
            $headers = WebPushCrypto::headers(
                (string) $device->endpoint, $vapid['subject'], WebPushCrypto::unb64($vapid['public']), WebPushCrypto::unb64($vapid['private']), 3600, 'high',
            );

            $response = Http::withHeaders($headers)->withBody($body, 'application/octet-stream')
                ->timeout(10)->connectTimeout(5)->post((string) $device->endpoint);

            if ($response->successful()) {
                return 'ok';
            }

            $this->lastError = mb_substr('HTTP '.$response->status().' '.trim((string) $response->body()), 0, 300);

            // 404 / 410: the browser removed the subscription for good
            return in_array($response->status(), [404, 410], true) ? 'gone' : 'retry';
        } catch (\Throwable $e) {
            $this->lastError = mb_substr($e->getMessage(), 0, 300);

            return 'retry';
        }
    }
}
