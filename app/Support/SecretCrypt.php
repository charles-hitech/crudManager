<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * The ERPLY password / proxy list kept in the `settings` table are stored with Laravel's encryption (APP_KEY),
 * like the Shopify tokens. They must be readable again (they are sent to ERPLY), so they cannot be hashed.
 * Every stored value is encrypted; there is no plain-text fallback.
 */
final class SecretCrypt
{
    /** Setting keys (table `settings`) whose value is always stored encrypted. */
    public const SETTING_KEYS = [];

    /**
     * Connection identity (not secret in the sense of a password, but it tells a database dump which ERPLY account / Shopify store
     * this is): encrypted too, but read with the tolerant `read()` so a value saved before the migration still works.
     */
    public const IDENTITY_KEYS = [];

    /** Every setting key stored encrypted. */
    public static function keys(): array
    {
        return array_merge(self::SETTING_KEYS, self::IDENTITY_KEYS);
    }

    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        // Already an encrypted payload (e.g. a value read straight from the DB): never encrypt twice.
        try {
            Crypt::decryptString($plain);

            return $plain;
        } catch (DecryptException) {
            return Crypt::encryptString($plain);
        }
    }

    /** Plain text of an identity value: decrypted when it is a payload, otherwise (legacy plain text) returned as it is. */
    public static function read(?string $stored): string
    {
        $value = (string) $stored;
        if ($value === '') {
            return '';
        }
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }

    /** @param array<string, mixed> $settings key => stored value; decrypts the identity keys in place. */
    public static function readMap(array $settings): array
    {
        foreach (self::IDENTITY_KEYS as $k) {
            if (isset($settings[$k])) {
                $settings[$k] = self::read((string) $settings[$k]);
            }
        }

        return $settings;
    }

    /** Plain text of a stored value; '' when empty or when it cannot be decrypted (wrong APP_KEY / tampered). */
    public static function decrypt(?string $stored): string
    {
        $value = (string) $stored;
        if ($value === '') {
            return '';
        }
        // A value that was encrypted twice by mistake unwraps layer by layer; a real password is not a payload.
        for ($i = 0; $i < 3; $i++) {
            try {
                $value = Crypt::decryptString($value);
            } catch (DecryptException) {
                if ($i === 0) {
                    Log::error('SecretCrypt: cannot decrypt a stored secret - wrong APP_KEY, or it was never encrypted (run php artisan migrate).');

                    return '';
                }

                return $value;
            }
        }

        return $value;
    }
}
