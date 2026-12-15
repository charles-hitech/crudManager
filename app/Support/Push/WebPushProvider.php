<?php

namespace App\Support\Push;

use App\Support\PushSettings;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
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
            $webPush = new WebPush(['VAPID' => [
                'subject' => $vapid['subject'], 'publicKey' => $vapid['public'], 'privateKey' => $vapid['private'],
            ]], ['TTL' => 3600, 'urgency' => 'high'], new \GuzzleHttp\Client(['timeout' => 10, 'connect_timeout' => 5]));

            $report = $webPush->sendOneNotification(
                Subscription::create(['endpoint' => $device->endpoint, 'publicKey' => $device->p256dh, 'authToken' => $device->auth, 'contentEncoding' => 'aes128gcm']),
                json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            );

            if ($report->isSuccess()) {
                return 'ok';
            }

            $this->lastError = mb_substr((string) $report->getReason(), 0, 300);

            return $report->isSubscriptionExpired() ? 'gone' : 'retry';
        } catch (\Throwable $e) {
            $this->lastError = mb_substr($e->getMessage(), 0, 300);

            return 'retry';
        }
    }
}
