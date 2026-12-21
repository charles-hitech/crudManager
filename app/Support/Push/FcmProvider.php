<?php

namespace App\Support\Push;

use App\Support\PushSettings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Settings\Models\PushDevice;

/**
 * Google Firebase Cloud Messaging (HTTP v1). Needs a Firebase project: a service-account JSON (server side, stored encrypted) and the
 * web app config + Web Push key (public values the browser needs to get a device token). No extra PHP library: the OAuth JWT is
 * signed with OpenSSL. Messages are data-only, so our own service worker (/sw.js) shows them like any other push.
 */
final class FcmProvider implements PushProvider
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private ?string $lastError = null;

    public function key(): string
    {
        return 'fcm';
    }

    public function label(): string
    {
        return 'Google FCM (Firebase)';
    }

    public function description(): string
    {
        return 'Google Firebase Cloud Messaging for phones and browsers. Needs a free Firebase project: a service-account key plus the web app config.';
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    public function isConfigured(): bool
    {
        return PushSettings::fcmAccount() !== null && PushSettings::fcmWeb() !== null;
    }

    public function send(PushDevice $device, array $message): string
    {
        $this->lastError = null;
        $account = PushSettings::fcmAccount();
        if (! $account) {
            $this->lastError = 'The FCM credentials are not set up.';

            return 'retry';
        }
        $body = ['message' => [
            'token' => (string) $device->endpoint,
            'data' => array_map('strval', Arr::only($message, ['title', 'body', 'url', 'tag', 'sound', 'sound_url', 'level'])),
            'webpush' => ['headers' => ['TTL' => '3600', 'Urgency' => 'high']],
            // Android: name of the chosen sound (a raw resource / channel of that name in the app; 'default' when silent or unset)
            'android' => ['priority' => 'HIGH', 'notification' => ['sound' => in_array($message['sound'] ?? 'none', array_keys(\App\Support\PushSettings::SOUNDS), true) ? (string) $message['sound'] : 'default']],
        ]];

        try {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $res = Http::withToken(self::accessToken($account, $attempt > 0))->timeout(10)->acceptJson()
                    ->post('https://fcm.googleapis.com/v1/projects/'.$account['project_id'].'/messages:send', $body);
                if ($res->status() === 401 && $attempt === 0) {
                    continue; // the cached access token was refused: fetch a fresh one once
                }
                break;
            }
        } catch (\Throwable $e) {
            $this->lastError = mb_substr($e->getMessage(), 0, 300);

            return 'retry';
        }

        if ($res->successful()) {
            return 'ok';
        }
        $status = (string) $res->json('error.status', '');
        $this->lastError = mb_substr('FCM '.$res->status().($status !== '' ? ' '.$status : '').': '.(string) $res->json('error.message', 'not delivered'), 0, 300);

        // The token is dead (app data cleared, notifications revoked, token rotated): remove the device.
        if ($res->status() === 404 || $status === 'UNREGISTERED' || ($res->status() === 400 && $status === 'INVALID_ARGUMENT' && str_contains((string) $res->json('error.message'), 'token'))) {
            return 'gone';
        }

        return 'retry';
    }

    /** Check the credentials without sending anything: a fresh access token, then a validate-only call. @return array{ok: bool, message: string} */
    public function check(): array
    {
        $account = PushSettings::fcmAccount();
        if (! $account) {
            return ['ok' => false, 'message' => 'Save the service-account key first.'];
        }
        try {
            $token = self::accessToken($account, true);
            $res = Http::withToken($token)->timeout(10)->acceptJson()->post('https://fcm.googleapis.com/v1/projects/'.$account['project_id'].'/messages:send', ['validate_only' => true, 'message' => ['token' => 'connection-check']]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 300)];
        }
        $status = (string) $res->json('error.status', '');
        // A made-up token is rejected as INVALID_ARGUMENT: that means Google accepted our credentials and the FCM API is on.
        if ($res->successful() || $status === 'INVALID_ARGUMENT') {
            return ['ok' => true, 'message' => 'Connected to Firebase project "'.$account['project_id'].'".'];
        }

        return ['ok' => false, 'message' => mb_substr('Google answered '.$res->status().($status !== '' ? ' '.$status : '').': '.(string) $res->json('error.message', 'the request was refused'), 0, 300)];
    }

    /** Ask Google whether a device token is valid for this Firebase project, without sending anything. Null = fine, else the reason. */
    public function validateToken(string $deviceToken): ?string
    {
        $account = PushSettings::fcmAccount();
        if (! $account) {
            return 'The FCM credentials are not set up.';
        }
        try {
            $res = Http::withToken(self::accessToken($account))->timeout(10)->acceptJson()
                ->post('https://fcm.googleapis.com/v1/projects/'.$account['project_id'].'/messages:send', ['validate_only' => true, 'message' => ['token' => $deviceToken]]);
        } catch (\Throwable $e) {
            return mb_substr($e->getMessage(), 0, 300);
        }
        if ($res->successful()) {
            return null;
        }
        $status = (string) $res->json('error.status', '');
        if ($res->status() === 404 || $status === 'UNREGISTERED' || $status === 'INVALID_ARGUMENT' || $status === 'SENDER_ID_MISMATCH') {
            return 'Google does not accept this device token for the Firebase project "'.$account['project_id'].'". Check that it is a registration token from the same project and is not expired.';
        }

        return mb_substr('Google answered '.$res->status().($status !== '' ? ' '.$status : '').': '.(string) $res->json('error.message', 'the request was refused'), 0, 300);
    }

    /** OAuth access token for the service account (cached until shortly before it expires). @throws \RuntimeException */
    public static function accessToken(array $account, bool $fresh = false): string
    {
        $cacheKey = 'push.fcm.token.'.sha1((string) ($account['client_email'] ?? ''));
        if (! $fresh && ($cached = Cache::get($cacheKey))) {
            return (string) $cached;
        }
        $res = Http::asForm()->timeout(10)->post(self::TOKEN_URL, ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => self::jwt($account, time())]);
        $token = (string) $res->json('access_token', '');
        if (! $res->successful() || $token === '') {
            throw new \RuntimeException('Google refused the service-account key: '.mb_substr((string) ($res->json('error_description') ?: $res->json('error') ?: 'HTTP '.$res->status()), 0, 200));
        }
        Cache::put($cacheKey, $token, max(60, (int) $res->json('expires_in', 3600) - 300));

        return $token;
    }

    /** The signed RS256 assertion Google exchanges for an access token. @throws \RuntimeException */
    public static function jwt(array $account, int $now): string
    {
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $input = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$b64(json_encode([
            'iss' => $account['client_email'], 'scope' => self::SCOPE, 'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600,
        ]));
        $key = openssl_pkey_get_private((string) ($account['private_key'] ?? ''));
        if (! $key || ! openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('The service-account private key cannot be used for signing.');
        }

        return $input.'.'.$b64($signature);
    }
}
