<?php

namespace Tests\Unit;

use App\Support\Push\WebPushCrypto as C;
use PHPUnit\Framework\TestCase;

class WebPushCryptoTest extends TestCase
{
    // RFC 8291 section 5 example
    private const AS_PRIVATE = 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw';

    private const AS_PUBLIC = 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8';

    private const UA_PUBLIC = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';

    private const AUTH = 'BTBZMqHH6r4Tts7J_aSIgg';

    private const SALT = 'DGv6ra1nlYgDCS1FRnbzlw';

    private const TEXT = 'When I grow up, I want to be a watermelon';

    private const EXPECTED = 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN';

    private function local(): array
    {
        return ['private' => C::unb64(self::AS_PRIVATE), 'public' => C::unb64(self::AS_PUBLIC)];
    }

    public function test_rfc8291_example_vector(): void
    {
        $body = C::encrypt(self::TEXT, C::unb64(self::UA_PUBLIC), C::unb64(self::AUTH), $this->local(), C::unb64(self::SALT), 0);
        $this->assertSame(self::EXPECTED, C::b64($body));
    }

    public function test_round_trip_with_a_fresh_browser_key(): void
    {
        $browser = C::newKeyPair();
        $auth = random_bytes(16);
        $body = C::encrypt('hello push', $browser['public'], $auth);

        // decrypt as the browser would (RFC 8291 section 4)
        $salt = substr($body, 0, 16);
        $this->assertSame(4096, unpack('N', substr($body, 16, 4))[1]);
        $this->assertSame(65, ord($body[20]));
        $asPublic = substr($body, 21, 65);
        $cipher = substr($body, 86, -16);
        $tag = substr($body, -16);
        $ref = new \ReflectionMethod(C::class, 'ecdh');
        $ref->setAccessible(true);
        $secret = $ref->invoke(null, $browser, $asPublic);
        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0".$browser['public'].$asPublic, $auth);
        $record = openssl_decrypt($cipher, 'aes-128-gcm', hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt), OPENSSL_RAW_DATA, hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt), $tag);
        $this->assertNotFalse($record);
        $this->assertSame('hello push', rtrim($record, "\0") === '' ? '' : substr(rtrim($record, "\0"), 0, -1));
        $this->assertSame(2820, strlen($record));
    }

    public function test_vapid_jwt_verifies_and_has_the_expected_shape(): void
    {
        $keys = C::createVapidKeys();
        $pub = C::unb64($keys['publicKey']);
        $this->assertSame(65, strlen($pub));
        $this->assertSame(32, strlen(C::unb64($keys['privateKey'])));

        $headers = C::headers('https://fcm.googleapis.com/fcm/send/abc', 'mailto:ops@example.com', $pub, C::unb64($keys['privateKey']), 60, 'normal');
        $this->assertSame('aes128gcm', $headers['Content-Encoding']);
        $this->assertSame('60', $headers['TTL']);
        $this->assertSame('normal', $headers['Urgency']);
        $this->assertMatchesRegularExpression('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k='.preg_quote($keys['publicKey'], '/').'$/', $headers['Authorization']);

        preg_match('/t=([^,]+)\.([^,]+)\.([^,]+),/', $headers['Authorization'], $m);
        $claims = json_decode(C::unb64($m[2]), true);
        $this->assertSame('https://fcm.googleapis.com', $claims['aud']);
        $this->assertSame('mailto:ops@example.com', $claims['sub']);
        $this->assertEqualsWithDelta(time() + 43200, $claims['exp'], 5);
        $sig = C::unb64($m[3]);
        $this->assertSame(64, strlen($sig));

        // verify the signature: raw r||s -> DER, then openssl_verify with the public key
        $der = function (string $int): string {
            $int = ltrim($int, "\0");
            $int = ($int === '' || (ord($int[0]) & 0x80)) ? "\0".$int : $int;

            return "\x02".chr(strlen($int)).$int;
        };
        $seq = $der(substr($sig, 0, 32)).$der(substr($sig, 32));
        $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$pub;
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
        $this->assertSame(1, openssl_verify($m[1].'.'.$m[2], "\x30".chr(strlen($seq)).$seq, $pem, OPENSSL_ALGO_SHA256));
    }

    public function test_bad_inputs_are_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        C::encrypt('x', 'short', str_repeat('a', 16));
    }
}
