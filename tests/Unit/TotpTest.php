<?php

namespace Tests\Unit;

use App\Support\Totp;
use PHPUnit\Framework\TestCase;

class TotpTest extends TestCase
{
    // RFC 6238 appendix B (SHA1, secret "12345678901234567890", last six digits of the 8-digit values).
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function test_rfc6238_vectors(): void
    {
        foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 2000000000 => '279037'] as $time => $code) {
            $this->assertSame($code, Totp::code(self::SECRET, Totp::step($time)), "time $time");
        }
    }

    public function test_verify_window_and_replay(): void
    {
        $t = 1234567890;
        $step = Totp::step($t);
        $this->assertSame($step, Totp::verify(self::SECRET, '005924', 0, 1, $t));
        $this->assertSame($step, Totp::verify(self::SECRET, '005924', 0, 1, $t + 30), 'one step late still valid');
        $this->assertNull(Totp::verify(self::SECRET, '005924', 0, 1, $t + 120), 'outside the window');
        $this->assertNull(Totp::verify(self::SECRET, '005924', $step, 1, $t), 'same step twice is refused');
        $this->assertNull(Totp::verify(self::SECRET, '000000', 0, 1, $t));
    }

    public function test_secret_is_base32(): void
    {
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', Totp::generateSecret(32));
    }
}
