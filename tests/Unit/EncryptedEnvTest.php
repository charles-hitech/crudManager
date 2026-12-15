<?php

namespace Tests\Unit;

use App\Support\EncryptedEnv;
use Illuminate\Encryption\Encrypter;
use PHPUnit\Framework\TestCase;

class EncryptedEnvTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'encenv_'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/.env*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        foreach (['ENCENV_TEST_A', 'ENCENV_TEST_B'] as $n) {
            putenv($n);
            unset($_ENV[$n], $_SERVER[$n]);
        }
    }

    private function encrypt(string $plain): string
    {
        $raw = random_bytes(32);
        file_put_contents($this->dir.'/.env.encrypted', (new Encrypter($raw, 'AES-256-CBC'))->encrypt($plain)); // exactly what `php artisan env:encrypt` writes

        return 'base64:'.base64_encode($raw);
    }

    public function test_loads_values_from_the_encrypted_file_in_memory(): void
    {
        $key = $this->encrypt("ENCENV_TEST_A=hello\nENCENV_TEST_B=\"with space\"\n");

        $this->assertTrue(EncryptedEnv::load($this->dir, $key));
        $this->assertSame('hello', getenv('ENCENV_TEST_A'));
        $this->assertSame('with space', $_ENV['ENCENV_TEST_B']);
        $this->assertFileDoesNotExist($this->dir.'/.env', 'nothing plain is written to disk');
    }

    public function test_a_plain_env_wins_and_nothing_is_loaded(): void
    {
        $key = $this->encrypt("ENCENV_TEST_A=from-encrypted\n");
        file_put_contents($this->dir.'/.env', "ENCENV_TEST_A=from-plain\n");

        $this->assertFalse(EncryptedEnv::load($this->dir, $key));
        $this->assertFalse(getenv('ENCENV_TEST_A'));
    }

    public function test_no_encrypted_file_is_a_no_op(): void
    {
        $this->assertFalse(EncryptedEnv::load($this->dir, 'base64:'.base64_encode(random_bytes(32))));
    }

    public function test_seed_is_found_in_the_runtime_folder_and_older_locations_still_work(): void
    {
        $deploy = $this->dir.'/staging_app';
        $app = $deploy.'/releases/20261211000000';
        $home = $this->dir.'/home';
        mkdir($app, 0777, true);
        mkdir($home.'/.config/runtime', 0777, true);
        mkdir($home.'/.laravel-keys', 0777, true);
        $this->assertNull(EncryptedEnv::findKey($app, $home), 'nothing anywhere');

        file_put_contents($deploy.'/.env.key', 'base64:oldest');
        $this->assertSame('base64:oldest', EncryptedEnv::findKey($app, $home), 'oldest location still works');

        file_put_contents($home.'/.laravel-keys/staging_app.key', 'base64:previous');
        $this->assertSame('base64:previous', EncryptedEnv::findKey($app, $home), 'previous location beats the oldest');

        file_put_contents($home.'/.config/runtime/staging_app.dat', "base64:new\n");
        $this->assertSame('base64:new', EncryptedEnv::findKey($app, $home), 'new location wins, newline trimmed');

        // another deploy folder in the same account has its own seed
        $this->assertNull(EncryptedEnv::findKey($this->dir.'/production_app/releases/1', $home));

        foreach ([$deploy.'/.env.key', $home.'/.laravel-keys/staging_app.key', $home.'/.config/runtime/staging_app.dat'] as $f) {
            unlink($f);
        }
        foreach ([$home.'/.laravel-keys', $home.'/.config/runtime', $home.'/.config', $home, $app, $deploy.'/releases', $deploy] as $d) {
            rmdir($d);
        }
    }

    public function test_seed_env_var_new_and_old_name(): void
    {
        $app = $this->dir.'/app';
        mkdir($app);

        putenv('LARAVEL_ENV_ENCRYPTION_KEY=base64:old-name');
        $this->assertSame('base64:old-name', EncryptedEnv::findKey($app, $this->dir.'/nohome'), 'old env var name still works');

        putenv('APP_ENV_SEED=base64:new-name');
        $this->assertSame('base64:new-name', EncryptedEnv::findKey($app, $this->dir.'/nohome'), 'new env var name wins');

        putenv('APP_ENV_SEED');
        putenv('LARAVEL_ENV_ENCRYPTION_KEY');
        rmdir($app);
    }

    public function test_existing_environment_variables_are_not_overwritten(): void
    {
        putenv('ENCENV_TEST_A=real-server-value');
        $key = $this->encrypt("ENCENV_TEST_A=from-encrypted\n");

        EncryptedEnv::load($this->dir, $key);
        $this->assertSame('real-server-value', getenv('ENCENV_TEST_A'));
    }
}
