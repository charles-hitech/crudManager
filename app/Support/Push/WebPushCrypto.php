<?php

namespace App\Support\Push;

/**
 * Standard Web Push without a library: payload encryption (RFC 8291, aes128gcm / RFC 8188) and VAPID
 * (RFC 8292, ES256 JWT). Needs only PHP's openssl extension. All keys are raw bytes unless a name says base64url.
 */
final class WebPushCrypto
{
    /** The browser push services accept up to 4096 bytes per record; pad the message to this size so its length is not visible. */
    public const PAD_TO = 2820;

    public const RECORD_SIZE = 4096;

    public static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function unb64(string $text): string
    {
        $text = strtr(trim($text), '-_', '+/');

        return (string) base64_decode(str_pad($text, strlen($text) + (4 - strlen($text) % 4) % 4, '='), true);
    }

    /**
     * A new P-256 key pair: ['private' => 32 bytes, 'public' => 65 bytes (04 || x || y)]. Where OpenSSL has no config
     * file (typical on Windows / Laragon: "Unable to create the key") it retries with one found next to PHP.
     *
     * @return array{private: string, public: string}
     */
    public static function newKeyPair(): array
    {
        $options = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $key = @openssl_pkey_new($options);

        if (! $key) {
            $dir = dirname(PHP_BINARY);
            foreach ([getenv('OPENSSL_CONF') ?: '', $dir.'/extras/ssl/openssl.cnf', $dir.'/openssl.cnf', 'C:/xampp/php/extras/ssl/openssl.cnf'] as $cnf) {
                if ($cnf !== '' && is_file($cnf) && ($key = @openssl_pkey_new($options + ['config' => $cnf]))) {
                    break;
                }
            }
        }

        $ec = $key ? (openssl_pkey_get_details($key)['ec'] ?? null) : null;
        if (! $ec || strlen($ec['d']) > 32) {
            throw new \RuntimeException('Could not create the keys: OpenSSL cannot make an EC key on this server (no openssl.cnf found). Set OPENSSL_CONF to your openssl.cnf and restart the web server.');
        }

        return [
            'private' => str_pad($ec['d'], 32, "\0", STR_PAD_LEFT),
            'public' => "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT),
        ];
    }

    /** A VAPID key pair as base64url text (the format stored in settings and given to browsers). @return array{publicKey: string, privateKey: string} */
    public static function createVapidKeys(): array
    {
        $pair = self::newKeyPair();

        return ['publicKey' => self::b64($pair['public']), 'privateKey' => self::b64($pair['private'])];
    }

    /**
     * Encrypt $payload for a browser subscription and return the full request body.
     *
     * @param  string  $uaPublic  subscription p256dh key, 65 raw bytes
     * @param  string  $authSecret  subscription auth secret, 16 raw bytes
     * @param  array{private: string, public: string}|null  $local  sender key (random per message; fixed only in tests)
     * @param  string|null  $salt  16 random bytes (fixed only in tests)
     */
    public static function encrypt(string $payload, string $uaPublic, string $authSecret, ?array $local = null, ?string $salt = null, int $padTo = self::PAD_TO): string
    {
        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04") {
            throw new \InvalidArgumentException('The subscription public key is not a valid P-256 key.');
        }
        if (strlen($authSecret) < 16) {
            throw new \InvalidArgumentException('The subscription auth secret is too short.');
        }
        $local ??= self::newKeyPair();
        $salt ??= random_bytes(16);

        $secret = self::ecdh($local, $uaPublic);
        // RFC 8291 section 3.3 / 3.4
        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0".$uaPublic.$local['public'], $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        // RFC 8188: one record = data, a 0x02 delimiter (last record) and optional zero padding
        $record = $payload."\x02";
        if (strlen($record) < $padTo) {
            $record = str_pad($record, $padTo, "\0", STR_PAD_RIGHT);
        }
        if (strlen($record) > self::RECORD_SIZE - 17) {
            throw new \InvalidArgumentException('The message is too long for one push record.');
        }
        $tag = '';
        $cipher = openssl_encrypt($record, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) {
            throw new \RuntimeException('Could not encrypt the push message.');
        }

        return $salt.pack('N', self::RECORD_SIZE).chr(65).$local['public'].$cipher.$tag;
    }

    /** The ES256 VAPID JWT for a push service origin (e.g. https://fcm.googleapis.com). Valid for 12 hours. */
    public static function vapidJwt(string $audience, string $subject, string $publicKey, string $privateKey, ?int $expires = null): string
    {
        $signing = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256']))
            .'.'.self::b64(json_encode(['aud' => $audience, 'exp' => $expires ?? time() + 43200, 'sub' => $subject], JSON_UNESCAPED_SLASHES));

        $pem = self::privateKeyPem($privateKey, $publicKey);
        if (! openssl_sign($signing, $der, $pem, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the VAPID token.');
        }

        return $signing.'.'.self::b64(self::derToRaw($der));
    }

    /** Request headers for a subscription endpoint: the VAPID Authorization plus the encoding headers. @return array<string, string> */
    public static function headers(string $endpoint, string $subject, string $publicKey, string $privateKey, int $ttl = 3600, string $urgency = 'high'): array
    {
        $parts = parse_url($endpoint);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            throw new \InvalidArgumentException('The subscription endpoint is not a valid URL.');
        }
        $audience = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return [
            'Content-Type' => 'application/octet-stream',
            'Content-Encoding' => 'aes128gcm',
            'TTL' => (string) $ttl,
            'Urgency' => $urgency,
            'Authorization' => 'vapid t='.self::vapidJwt($audience, $subject, $publicKey, $privateKey).', k='.self::b64($publicKey),
        ];
    }

    /** ECDH shared secret (32 bytes) between our private key and the browser's public key. */
    private static function ecdh(array $local, string $uaPublic): string
    {
        $peer = openssl_pkey_get_public(self::pem('PUBLIC KEY', hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$uaPublic));
        $mine = openssl_pkey_get_private(self::privateKeyPem($local['private'], $local['public']));
        $secret = ($peer && $mine) ? openssl_pkey_derive($peer, $mine, 32) : false;
        if ($secret === false) {
            throw new \RuntimeException('Could not derive the shared push secret (invalid subscription key?).');
        }

        return str_pad($secret, 32, "\0", STR_PAD_LEFT);
    }

    /** PEM (SEC1 ECPrivateKey) from the raw 32-byte private key and 65-byte public key. */
    private static function privateKeyPem(string $private, string $public): string
    {
        if (strlen($private) !== 32 || strlen($public) !== 65) {
            throw new \InvalidArgumentException('VAPID keys must be a 32 byte private and a 65 byte public P-256 key.');
        }
        $der = hex2bin('30770201010420').$private.hex2bin('a00a06082a8648ce3d030107a144034200').$public;

        return self::pem('EC PRIVATE KEY', $der);
    }

    private static function pem(string $label, string $der): string
    {
        return "-----BEGIN $label-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END $label-----\n";
    }

    /** ECDSA signature from ASN.1 DER (what OpenSSL gives) to the 64 byte r||s that JWT ES256 needs. */
    private static function derToRaw(string $der): string
    {
        $pos = 2 + ((ord($der[1]) & 0x80) ? (ord($der[1]) & 0x7F) : 0);
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $int = substr($der, $pos + 2, $len);
            $parts[] = str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }

        return $parts[0].$parts[1];
    }
}
