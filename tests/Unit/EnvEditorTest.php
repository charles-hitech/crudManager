<?php

namespace Tests\Unit;

use App\Support\EnvEditor;
use PHPUnit\Framework\TestCase;

class EnvEditorTest extends TestCase
{
    private function key(): string
    {
        return 'base64:'.base64_encode(random_bytes(32));
    }

    public function test_round_trip_matches_what_env_encrypt_and_decrypt_do(): void
    {
        $key = $this->key();
        $plain = "APP_NAME=Erply\nDB_PASSWORD=\"s3cr et\"\n";

        $payload = EnvEditor::encrypt($plain, $key);

        $this->assertStringNotContainsString('s3cr', $payload);
        $this->assertSame($plain, EnvEditor::decrypt($payload, $key));
    }

    public function test_wrong_or_invalid_key_fails_cleanly(): void
    {
        $payload = EnvEditor::encrypt("A=1\n", $this->key());

        $this->expectException(\RuntimeException::class);
        EnvEditor::decrypt($payload, $this->key());
    }

    public function test_a_key_of_the_wrong_length_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);
        EnvEditor::encrypt("A=1\n", 'base64:'.base64_encode('short'));
    }

    public function test_validate_accepts_good_and_rejects_broken_text(): void
    {
        $this->assertNull(EnvEditor::validate("A=1\nB=\"two words\"\n# comment\n"));
        $error = EnvEditor::validate("A=\"topsecret\" oops\n");
        $this->assertNotNull($error);
        $this->assertStringNotContainsString('topsecret', $error, 'the message never shows a value');
        $this->assertNotNull(EnvEditor::validate("A B=1\n"));
    }

    public function test_diff_lists_names_only(): void
    {
        $diff = EnvEditor::diffNames("A=1\nB=secret-old\nC=3\n", "A=1\nB=secret-new\nD=4\n");

        $this->assertSame(['D'], $diff['added']);
        $this->assertSame(['C'], $diff['removed']);
        $this->assertSame(['B'], $diff['changed']);
        $this->assertStringNotContainsString('secret', json_encode($diff));
    }

    public function test_only_the_installed_copy_counts_as_the_server_copy(): void
    {
        $this->assertTrue(EnvEditor::isServerCopy('/home/u/staging_app/current/.env.encrypted'));
        $this->assertFalse(EnvEditor::isServerCopy('/work/project/.env.staging.encrypted'));
    }
}
