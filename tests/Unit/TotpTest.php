<?php

namespace Tests\Unit;

use App\Support\Totp;
use PHPUnit\Framework\TestCase;

class TotpTest extends TestCase
{
    public function test_rfc6238_vectors(): void
    {
        // RFC 6238 appendix B, SHA-1, secret "12345678901234567890" (base32 below), last 6 digits of the 8-digit values.
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037'] as $time => $code) {
            $this->assertSame($code, Totp::currentCode($secret, $time));
        }
    }

    public function test_verify_window_and_replay(): void
    {
        $secret = Totp::generateSecret(32);
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $t = 1_700_000_000;
        $now = Totp::timeStep($t);
        $this->assertSame($now, Totp::verifyNewer($secret, Totp::code($secret, $now), 0, 1, $t));
        $this->assertSame($now - 1, Totp::verifyNewer($secret, Totp::code($secret, $now - 1), 0, 1, $t));
        $this->assertSame($now + 1, Totp::verifyNewer($secret, Totp::code($secret, $now + 1), 0, 1, $t));
        $this->assertFalse(Totp::verifyNewer($secret, Totp::code($secret, $now - 2), 0, 1, $t));
        $this->assertFalse(Totp::verifyNewer($secret, Totp::code($secret, $now + 2), 0, 1, $t));
        // replay: the same step is refused once it was accepted
        $this->assertFalse(Totp::verifyNewer($secret, Totp::code($secret, $now), $now, 1, $t));
        // junk
        $this->assertFalse(Totp::verifyNewer($secret, '12345', 0, 1, $t));
        $this->assertFalse(Totp::verifyNewer($secret, 'abcdef', 0, 1, $t));
    }
}
