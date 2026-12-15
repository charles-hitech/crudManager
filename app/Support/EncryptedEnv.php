<?php

namespace App\Support;

use Dotenv\Dotenv;
use Illuminate\Encryption\Encrypter;

/**
 * Boot-time loader for an encrypted env file (made by `php artisan env:encrypt`). Decrypts in memory on every
 * boot; nothing plain is written to disk. A plain .env always wins, so local development is unchanged.
 * Runs from bootstrap/app.php, before Laravel boots. Setup and operation are described in the private docs.
 */
final class EncryptedEnv
{
    public const FILE = '.env.encrypted';

    /** Folder (relative to the home folder) and file extension of the stored secret. */
    public const SEED_DIR = '.config/runtime';

    public const SEED_EXT = '.dat';

    public const ENV_VAR = 'APP_ENV_SEED';

    public const ENV_FILE_VAR = 'APP_ENV_SEED_FILE';

    /** Loads the encrypted env into the process. Returns true when it did. Never throws, never prints a value. */
    public static function load(string $basePath, ?string $keyOverride = null, ?string $homeOverride = null): bool
    {
        $file = $basePath.DIRECTORY_SEPARATOR.self::FILE;

        // A plain .env (file or symlink target) is used as before; so is a missing encrypted file.
        if (is_file($basePath.DIRECTORY_SEPARATOR.'.env') || ! is_file($file)) {
            return false;
        }

        $key = $keyOverride ?? self::findKey($basePath, $homeOverride);
        if ($key === null || $key === '') {
            self::fail('no decryption secret found');
        }

        try {
            $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
            $plain = (new Encrypter((string) $raw, 'AES-256-CBC'))->decrypt((string) file_get_contents($file)); // same call as `php artisan env:decrypt` (payload is serialized)
            $values = Dotenv::parse((string) $plain);
        } catch (\Throwable) {
            self::fail('could not decrypt '.self::FILE);
        }

        foreach ($values as $name => $value) {
            if ($value === null || getenv($name) !== false || isset($_ENV[$name]) || isset($_SERVER[$name])) {
                continue; // real server environment variables win, like with a normal .env
            }
            putenv("$name=$value");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }

        return true;
    }

    /** The decryption secret from the first place that has one, or null. Used by the boot loader and by `env:edit`. */
    public static function findKey(string $basePath, ?string $homeOverride = null): ?string
    {
        foreach ([self::ENV_VAR, 'LARAVEL_ENV_ENCRYPTION_KEY'] as $var) {
            $fromEnv = getenv($var);
            if (is_string($fromEnv) && $fromEnv !== '') {
                return trim($fromEnv);
            }
        }

        $deploy = self::deployFolder($basePath);
        $name = basename($deploy);
        $home = $homeOverride ?? self::homeDir();
        $sep = DIRECTORY_SEPARATOR;

        $candidates = array_filter([
            getenv(self::ENV_FILE_VAR) ?: null,
            getenv('LARAVEL_ENV_KEY_FILE') ?: null,
            $home !== null ? $home.$sep.self::SEED_DIR.$sep.$name.self::SEED_EXT : null,
            $home !== null ? $home.$sep.'.laravel-keys'.$sep.$name.'.key' : null, // previous location
            $deploy.$sep.'.env.key', // oldest location
        ]);
        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                $key = trim((string) file_get_contents($path));
                if ($key !== '') {
                    return $key;
                }
            }
        }

        return null;
    }

    /** <deploy>/releases/<id> -> <deploy>; any other app folder -> the folder above it. */
    private static function deployFolder(string $basePath): string
    {
        $parent = dirname($basePath);

        return basename($parent) === 'releases' ? dirname($parent) : $parent;
    }

    private static function homeDir(): ?string
    {
        $home = getenv('HOME');
        if (is_string($home) && $home !== '') {
            return rtrim($home, '/\\');
        }
        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $info = posix_getpwuid(posix_geteuid());
            if (is_array($info) && ! empty($info['dir'])) {
                return rtrim($info['dir'], '/\\');
            }
        }

        return null;
    }

    private static function fail(string $why): never
    {
        http_response_code(500);
        error_log('EncryptedEnv: '.$why);
        exit('Server configuration error. See the server error log.');
    }
}
