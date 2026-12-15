<?php

namespace App\Support;

/** Time-based one-time passwords (RFC 6238: HMAC-SHA1, 6 digits, 30 second steps) with base32 secrets. */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public const PERIOD = 30;

    public static function generateSecret(int $length = 32): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= self::ALPHABET[random_int(0, 31)];
        }

        return $out;
    }

    public static function base32Decode(string $s): string
    {
        $s = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s));
        $bits = '';
        foreach (str_split($s) as $c) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $bytes .= chr(bindec($byte));
            }
        }

        return $bytes;
    }

    public static function step(?int $time = null): int
    {
        return intdiv($time ?? time(), self::PERIOD);
    }

    /** The six-digit code for one time step. */
    public static function code(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $o = ord($hash[19]) & 0x0F;
        $n = ((ord($hash[$o]) & 0x7F) << 24) | (ord($hash[$o + 1]) << 16) | (ord($hash[$o + 2]) << 8) | ord($hash[$o + 3]);

        return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * The matching time step when $code is valid within +-$window steps and the step is newer than $after, else null.
     * Passing the last accepted step as $after refuses a replayed code.
     */
    public static function verify(string $secret, string $code, int $after = 0, int $window = 1, ?int $time = null): ?int
    {
        $now = self::step($time);
        $found = null;
        for ($s = $now - $window; $s <= $now + $window; $s++) {
            if (hash_equals(self::code($secret, $s), $code) && $s > $after) {
                $found = $s;
            }
        }

        return $found;
    }

    public static function url(string $issuer, string $account, string $secret): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($account).'?secret='.$secret.'&issuer='.rawurlencode($issuer);
    }
}
