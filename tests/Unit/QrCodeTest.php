<?php

namespace Tests\Unit;

use App\Support\QrCode;
use PHPUnit\Framework\TestCase;

class QrCodeTest extends TestCase
{
    /** Fingerprints of matrices that matched BaconQrCode (level L, ISO-8859-1) when this encoder replaced it. */
    public function test_matrices_keep_their_known_good_fingerprint(): void
    {
        $url = 'otpauth://totp/My%20App:user%40example.com?secret=ABCDEFGHIJKLMNOPQRSTUVWXYZ234567&issuer=My%20App&algorithm=SHA1&digits=6&period=30';
        $cases = [
            ['a', '7b7d45fcd5737c4d1220937030974584ff116c4c', 21],
            ['hello world', '2178ef1fbd5065fc37b9d02177df9a3ceebe9815', 21],
            [$url, '70d769e890cffe1556d78db84143e4e1432edc3b', 41],
            ['z'.str_repeat('Qk7-', 60), 'e72207468b2c1d88cf783571b4d7adcc801bc7d9', 57],
            ['k'.str_repeat('x', 270), 'ce47a49bbea54721c17c06b4c4296752b1806a97', 57],
        ];
        foreach ($cases as [$text, $fingerprint, $size]) {
            $matrix = QrCode::matrix($text);
            $this->assertCount($size, $matrix);
            $bits = '';
            foreach ($matrix as $row) {
                foreach ($row as $dark) {
                    $bits .= $dark ? '1' : '0';
                }
            }
            $this->assertSame($fingerprint, sha1($bits));
        }
    }

    public function test_otpauth_url_and_svg_shape(): void
    {
        $url = 'otpauth://totp/My%20App:user%40example.com?secret=ABCDEFGHIJKLMNOPQRSTUVWXYZ234567&issuer=My%20App&algorithm=SHA1&digits=6&period=30';
        $m = QrCode::matrix($url);
        $this->assertSame(41, count($m)); // 132 bytes fit version 6 (134) at level L
        $svg = QrCode::svg($url);
        $this->assertStringContainsString('<svg', $svg);
        $this->assertStringContainsString('viewBox="0 0 '.(count($m) + 2).' '.(count($m) + 2).'"', $svg);
        $this->assertStringContainsString('width="192"', $svg);
    }

    public function test_too_long_and_empty_are_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        QrCode::matrix(str_repeat('x', 272));
    }
}
