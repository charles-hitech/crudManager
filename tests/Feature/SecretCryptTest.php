<?php

namespace Tests\Feature;

use App\Support\SecretCrypt;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class SecretCryptTest extends TestCase
{
    public function test_encrypted_value_is_not_the_plain_text_and_round_trips(): void
    {
        $stored = SecretCrypt::encrypt('s3cret!');

        $this->assertNotSame('s3cret!', $stored);
        $this->assertStringNotContainsString('s3cret!', $stored);
        $this->assertSame('s3cret!', SecretCrypt::decrypt($stored));
    }

    public function test_plain_text_is_not_accepted_as_a_stored_value(): void
    {
        $this->assertSame('', SecretCrypt::decrypt('p'));
    }

    public function test_empty_stays_empty(): void
    {
        $this->assertSame('', SecretCrypt::encrypt(''));
        $this->assertSame('', SecretCrypt::decrypt(null));
        $this->assertSame('', SecretCrypt::decrypt(''));
    }

    public function test_a_tampered_value_gives_empty_not_garbage(): void
    {
        $p = json_decode(base64_decode(Crypt::encryptString('x')), true);
        $p['mac'] = str_repeat('0', 64);
        $this->assertSame('', SecretCrypt::decrypt(base64_encode(json_encode($p))));
    }

    public function test_never_encrypts_twice_and_unwraps_a_double_encrypted_value(): void
    {
        $once = SecretCrypt::encrypt('pw');
        $this->assertSame($once, SecretCrypt::encrypt($once));
        $this->assertSame('pw', SecretCrypt::decrypt(Crypt::encryptString($once)));
    }
}
