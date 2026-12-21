<?php

namespace App\Support;

/**
 * TOTP (RFC 6238, SHA-1, 6 digits, 30 s) for two-factor sign-in. Secrets are plain base32, so they stay
 * compatible with every authenticator app and with secrets stored by the former library.
 */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public const PERIOD = 30;

    public const DIGITS = 6;

    /** Random base32 secret of $length characters (32 = 160 bits). */
    public static function generateSecret(int $length = 32): string
    {
        $secret = '';
        for ($i = 0; $i < $length; $i++) {
            $secret .= self::ALPHABET[random_int(0, 31)];
        }

        return $secret;
    }

    /** The otpauth:// link authenticator apps read from the QR code. */
    public static function otpUrl(string $issuer, string $account, string $secret): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($account)
            .'?secret='.$secret.'&issuer='.rawurlencode($issuer).'&algorithm=SHA1&digits='.self::DIGITS.'&period='.self::PERIOD;
    }

    public static function timeStep(?int $time = null): int
    {
        return intdiv($time ?? time(), self::PERIOD);
    }

    /** The code for a time step (counter). */
    public static function code(string $secret, int $step): string
    {
        $key = self::base32Decode($secret);
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($value % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function currentCode(string $secret, ?int $time = null): string
    {
        return self::code($secret, self::timeStep($time));
    }

    /**
     * The time step $code belongs to, or false. Looks $window steps either side of now, never at or before
     * $lastStep, so one code cannot be used twice.
     */
    public static function verifyNewer(string $secret, string $code, int $lastStep = 0, int $window = 1, ?int $time = null): int|false
    {
        if (strlen($code) !== self::DIGITS || ! ctype_digit($code) || strlen($secret) < 8) {
            return false;
        }

        $now = self::timeStep($time);
        $found = false;
        for ($step = max($lastStep + 1, $now - $window); $step <= $now + $window; $step++) {
            // no early exit: every step is compared, so timing does not reveal which one matched
            if (hash_equals(self::code($secret, $step), $code) && $found === false) {
                $found = $step;
            }
        }

        return $found;
    }

    public static function base32Decode(string $text): string
    {
        $text = rtrim(strtoupper(str_replace(' ', '', $text)), '=');
        if ($text === '' || strspn($text, self::ALPHABET) !== strlen($text)) {
            throw new \InvalidArgumentException('Invalid base32 secret.');
        }

        $bits = '';
        foreach (str_split($text) as $char) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
