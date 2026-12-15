<?php

namespace App\Support;

use Dotenv\Dotenv;
use Illuminate\Encryption\Encrypter;

/**
 * Logic behind `php artisan env:edit`: decrypt / validate / compare / encrypt an env file exactly the way
 * `php artisan env:encrypt` and `env:decrypt` do (AES-256-CBC, serialized payload). Never prints a value.
 */
final class EnvEditor
{
    public const CIPHER = 'AES-256-CBC';

    /** True for the installed server copy (.env.encrypted); the Git copy is .env.<name>.encrypted. */
    public static function isServerCopy(string $file): bool
    {
        return basename($file) === EncryptedEnv::FILE;
    }

    /** @throws \RuntimeException when the key does not open the payload */
    public static function decrypt(string $payload, string $key): string
    {
        try {
            return (string) self::encrypter($key)->decrypt($payload);
        } catch (\Throwable) {
            throw new \RuntimeException('The key does not open this file (wrong key or damaged file).');
        }
    }

    public static function encrypt(string $plain, string $key): string
    {
        return self::encrypter($key)->encrypt($plain);
    }

    /** Null when the text is a valid env file, otherwise a short reason (no values in it). */
    public static function validate(string $plain): ?string
    {
        try {
            Dotenv::parse($plain);

            return null;
        } catch (\Throwable $e) {
            // Dotenv quotes the offending text ("... at [KEY=value]"): drop it so a value is never shown
            return 'Not a valid env file: '.preg_replace('/\s+at \[.*$/s', '', $e->getMessage());
        }
    }

    /**
     * Variable NAMES that were added, removed or changed. Values are never returned.
     *
     * @return array{added:list<string>,removed:list<string>,changed:list<string>}
     */
    public static function diffNames(string $old, string $new): array
    {
        $a = Dotenv::parse($old);
        $b = Dotenv::parse($new);

        return [
            'added' => array_values(array_diff(array_keys($b), array_keys($a))),
            'removed' => array_values(array_diff(array_keys($a), array_keys($b))),
            'changed' => array_values(array_filter(array_intersect(array_keys($a), array_keys($b)), fn ($k) => $a[$k] !== $b[$k])),
        ];
    }

    private static function encrypter(string $key): Encrypter
    {
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

        if ($raw === false || ! Encrypter::supported((string) $raw, self::CIPHER)) {
            throw new \RuntimeException('The key is not a valid '.self::CIPHER.' key (expected base64:... as printed by env:encrypt).');
        }

        return new Encrypter((string) $raw, self::CIPHER);
    }
}
