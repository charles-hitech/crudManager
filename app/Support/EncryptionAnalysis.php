<?php

namespace App\Support;

use Illuminate\Encryption\Encrypter;

/**
 * Facts about the encryption this app uses, plus health checks of the setup. Never returns a key or a value:
 * shown on Settings > Data Protection ("Encryption in use").
 */
final class EncryptionAnalysis
{
    /**
     * @param  array<string,mixed>  $over  test overrides: cipher, key, debug, env
     * @return array{facts:list<array{label:string,value:string}>,checks:list<array{level:string,title:string,detail:string}>}
     */
    public static function run(array $over = []): array
    {
        $cipher = (string) ($over['cipher'] ?? config('app.cipher'));
        $rawKey = (string) ($over['key'] ?? config('app.key'));
        $key = str_starts_with($rawKey, 'base64:') ? base64_decode(substr($rawKey, 7), true) : $rawKey;
        $debug = (bool) ($over['debug'] ?? config('app.debug'));
        $env = (string) ($over['env'] ?? config('app.env'));

        $keySet = $rawKey !== '' && $key !== false && $key !== '';
        $keyValid = $keySet && Encrypter::supported($key, $cipher);
        $bits = $keySet ? strlen((string) $key) * 8 : 0;
        $strong = in_array(strtolower($cipher), ['aes-256-cbc', 'aes-256-gcm'], true);
        $hash = (string) config('hashing.driver', 'bcrypt');

        $facts = [
            ['label' => 'Cipher', 'value' => strtoupper($cipher).(strtolower($cipher) === 'aes-256-cbc' ? ' with a random IV per value and an HMAC-SHA-256 integrity tag' : '')],
            ['label' => 'Key', 'value' => $keySet ? "APP_KEY, {$bits}-bit (the key itself is never shown)" : 'not set'],
            ['label' => 'Stored format', 'value' => ColumnCrypt::PREFIX.'<payload>, one value per cell; the same text encrypts differently every time'],
            ['label' => 'Search index', 'value' => 'HMAC-SHA-256 of the normalised value (a one-way hash, key derived from APP_KEY); exact match only'],
            ['label' => 'Passwords', 'value' => strtoupper($hash).' hash (one way, cannot be decrypted)'],
            ['label' => 'Credentials', 'value' => 'ERPLY password / proxy list, Shopify tokens, mail password and master PIN are always encrypted'],
        ];

        $registered = ColumnCrypt::registry();
        $checks = [];
        $checks[] = ! $keySet
            ? self::c('fail', 'APP_KEY is not set', 'Nothing can be encrypted without it. Run php artisan key:generate.')
            : ($keyValid ? self::c('ok', 'Encryption key is valid', "The key fits {$cipher}.") : self::c('fail', 'Key does not fit the cipher', "APP_KEY is {$bits}-bit but {$cipher} needs a different length."));
        $checks[] = $strong ? self::c('ok', 'Strong cipher', 'AES-256 is used for stored values.') : self::c('warning', 'Cipher is not AES-256', "{$cipher} is weaker than AES-256: change APP_CIPHER and re-encrypt.");
        $checks[] = ($debug && $env === 'production')
            ? self::c('warning', 'Debug mode is on in production', 'Error pages can print data and settings. Set APP_DEBUG=false.')
            : self::c('ok', 'Debug pages are off', $debug ? "APP_DEBUG is on, but this is the {$env} environment." : 'APP_DEBUG is off.');
        $checks[] = $registered
            ? self::c('ok', 'Columns chosen for encryption', array_sum(array_map('count', $registered)).' column(s) in '.count($registered).' table(s).')
            : self::c('warning', 'No column is encrypted yet', 'Switch on the columns below, or use the risk analysis.');

        // Env file: is an encrypted copy of .env kept (php artisan env:encrypt), and is it up to date? Names and ages only.
        $encrypted = $over['env_encrypted'] ?? self::encryptedEnvFiles();
        $previous = (bool) ($over['previous_keys'] ?? config('app.previous_keys'));
        $facts[] = ['label' => 'Env file', 'value' => $encrypted
            ? 'Encrypted copy kept: '.implode(', ', array_keys($encrypted)).' (decryption key is never stored in the project)'
            : 'Only the plain .env on the server; no encrypted copy (php artisan env:encrypt)'];
        $checks[] = $encrypted
            ? self::c('ok', 'Encrypted .env copy exists', 'Safe to keep in Git; the decryption key must stay outside the repository.')
            : self::c('warning', 'No encrypted .env copy', 'Run php artisan env:encrypt --env=<name> and keep the key in a password manager and CI secret.');
        $envMtime = $over['env_mtime'] ?? (is_file(base_path('.env')) ? (int) filemtime(base_path('.env')) : 0);
        if ($encrypted && $envMtime > 0 && $envMtime > max($encrypted)) {
            $checks[] = self::c('warning', 'Encrypted .env copy is older than .env', '.env changed after it was encrypted: encrypt it again with the same key so the copy is not stale.');
        }
        if ($previous) {
            $checks[] = self::c('ok', 'Previous keys are kept', 'APP_PREVIOUS_KEYS is set, so data encrypted with an earlier key stays readable. Remove it after re-encrypting everything.');
        }

        return ['facts' => $facts, 'checks' => $checks];
    }

    /** @return array<string,int> file name => modified time, for .env.encrypted and .env.<name>.encrypted */
    private static function encryptedEnvFiles(): array
    {
        $out = [];
        foreach (array_merge(glob(base_path('.env.encrypted')) ?: [], glob(base_path('.env.*.encrypted')) ?: []) as $f) {
            $out[basename($f)] = (int) filemtime($f);
        }

        return $out;
    }

    private static function c(string $level, string $title, string $detail): array
    {
        return ['level' => $level, 'title' => $title, 'detail' => $detail];
    }
}
