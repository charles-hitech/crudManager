<?php

namespace Tests\Feature;

use App\Support\EnvEditor;
use Tests\TestCase;

class EnvEditCommandTest extends TestCase
{
    private string $dir;

    private string $keyA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'envedit_cmd_'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->keyA = 'base64:'.base64_encode(random_bytes(32));
    }

    protected function tearDown(): void
    {
        putenv('APP_ENV_SEED');
        foreach (glob($this->dir.'/.env*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function encrypted(string $name): string
    {
        $path = $this->dir.DIRECTORY_SEPARATOR.$name;
        file_put_contents($path, EnvEditor::encrypt("APP_NAME=Erply\n", $this->keyA));

        return $path;
    }

    public function test_the_server_copy_ignores_the_stored_key_and_asks_for_one(): void
    {
        putenv('APP_ENV_SEED='.$this->keyA); // the correct key is "stored", it must not be used
        $file = $this->encrypted('.env.encrypted');

        $this->artisan('env:edit', ['--file' => $file])
            ->expectsQuestion('Decryption key (base64:...)', 'base64:'.base64_encode(random_bytes(32)))
            ->expectsOutputToContain('does not open')
            ->assertExitCode(1);
    }

    public function test_the_server_copy_without_a_typed_key_and_without_a_terminal_stops(): void
    {
        putenv('APP_ENV_SEED='.$this->keyA);
        $file = $this->encrypted('.env.encrypted');

        $this->artisan('env:edit', ['--file' => $file, '--no-interaction' => true])
            ->expectsOutputToContain('the key must be typed')
            ->assertExitCode(1);
    }

    public function test_the_git_copy_still_uses_the_stored_key(): void
    {
        putenv('APP_ENV_SEED='.$this->keyA);
        $file = $this->encrypted('.env.staging.encrypted');
        $editor = $this->dir.DIRECTORY_SEPARATOR.'noop'.(PHP_OS_FAMILY === 'Windows' ? '.cmd' : '.sh');
        file_put_contents($editor, PHP_OS_FAMILY === 'Windows' ? "@echo off\r\n" : "#!/bin/sh\nexit 0\n");
        @chmod($editor, 0755);

        $this->artisan('env:edit', ['--file' => $file, '--editor' => $editor, '--no-interaction' => true])
            ->expectsOutputToContain('No changes')
            ->assertExitCode(0);

        @unlink($editor);
    }
}
