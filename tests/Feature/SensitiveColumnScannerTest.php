<?php

namespace Tests\Feature;

use App\Support\ColumnCrypt;
use App\Support\EncryptionAnalysis;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Settings\Services\ColumnEncryptor;
use Modules\Settings\Services\SensitiveColumnScanner;
use Tests\TestCase;

class SensitiveColumnScannerTest extends TestCase
{
    private const T = 'zz_sensitive_scan_test';

    protected function tearDown(): void
    {
        Schema::dropIfExists(self::T);
        ColumnCrypt::useRegistry(null);
        SensitiveColumnScanner::forget();
        parent::tearDown();
    }

    public function test_classify_by_column_name(): void
    {
        foreach (['bank_account', 'bsb', 'iban', 'tax_id', 'tfn', 'date_of_birth', 'dob', 'passport_no', 'card_number', 'drivers_licence'] as $c) {
            $this->assertSame('high', SensitiveColumnScanner::classify($c), $c);
        }
        foreach (['email', 'phone', 'mobile', 'address1', 'street', 'zip', 'postcode', 'contact_email'] as $c) {
            $this->assertSame('medium', SensitiveColumnScanner::classify($c), $c);
        }
        // ids, timestamps, technical fields and credentials are not "personal data" here
        foreach (['shopify_address_id', 'email_verified_at', 'ip_address', 'email_bidx', 'phone_bidx_l4', 'title', 'sku', 'password', 'api_token', 'discard_reason'] as $c) {
            $this->assertNull(SensitiveColumnScanner::classify($c), $c);
        }
    }

    public function test_scan_reports_plain_data_then_protected_after_conversion_and_skips_unique_columns(): void
    {
        Schema::dropIfExists(self::T);
        Schema::create(self::T, function ($t) {
            $t->id();
            $t->string('bank_account', 50)->nullable();
            $t->string('email', 150)->nullable();
            $t->string('phone', 50)->nullable()->unique();
            $t->string('title', 50)->nullable();
        });
        DB::table(self::T)->insert([['bank_account' => '123-456', 'email' => null, 'phone' => '1', 'title' => 'x'], ['bank_account' => '999', 'email' => null, 'phone' => '2', 'title' => 'y']]);

        $scan = SensitiveColumnScanner::fresh([self::T]);
        $by = collect($scan['items'])->keyBy('column');
        $this->assertSame(['bank_account', 'email'], $by->keys()->sort()->values()->all(), 'unique phone and title are not offered');
        $this->assertSame(['high', 'exposed', 2], [$by['bank_account']['risk'], $by['bank_account']['status'], $by['bank_account']['plain']]);
        $this->assertSame('empty', $by['email']['status'], 'no values, nothing to expose');
        $this->assertSame([1, 0], [$scan['high_exposed'], $scan['medium_exposed']]);

        ColumnEncryptor::convert(DB::connection(), self::T, 'bank_account');
        $after = collect(SensitiveColumnScanner::fresh([self::T])['items'])->keyBy('column');
        $this->assertSame('protected', $after['bank_account']['status']);
    }

    public function test_encryption_analysis_checks_the_cipher_and_key(): void
    {
        $good = EncryptionAnalysis::run(['cipher' => 'AES-256-CBC', 'key' => 'base64:'.base64_encode(random_bytes(32)), 'debug' => false, 'env' => 'production']);
        $levels = collect($good['checks'])->pluck('level', 'title');
        $this->assertSame('ok', $levels['Encryption key is valid']);
        $this->assertSame('ok', $levels['Strong cipher']);
        $this->assertSame('ok', $levels['Debug pages are off']);
        $this->assertStringContainsString('AES-256-CBC', $good['facts'][0]['value']);
        $this->assertStringNotContainsString('base64', json_encode($good), 'the key is never returned');

        $bad = EncryptionAnalysis::run(['cipher' => 'AES-256-CBC', 'key' => '', 'debug' => true, 'env' => 'production']);
        $levels = collect($bad['checks'])->pluck('level', 'title');
        $this->assertSame('fail', $levels['APP_KEY is not set']);
        $this->assertSame('warning', $levels['Debug mode is on in production']);

        $short = EncryptionAnalysis::run(['cipher' => 'AES-256-CBC', 'key' => 'base64:'.base64_encode('short'), 'debug' => false, 'env' => 'local']);
        $this->assertSame('fail', collect($short['checks'])->pluck('level', 'title')['Key does not fit the cipher']);
    }

    public function test_encryption_analysis_reports_the_encrypted_env_copy(): void
    {
        $none = EncryptionAnalysis::run(['env_encrypted' => [], 'previous_keys' => false]);
        $this->assertSame('warning', collect($none['checks'])->pluck('level', 'title')['No encrypted .env copy']);

        $stale = EncryptionAnalysis::run(['env_encrypted' => ['.env.staging.encrypted' => 1000], 'env_mtime' => 2000, 'previous_keys' => true]);
        $levels = collect($stale['checks'])->pluck('level', 'title');
        $this->assertSame('ok', $levels['Encrypted .env copy exists']);
        $this->assertSame('warning', $levels['Encrypted .env copy is older than .env']);
        $this->assertSame('ok', $levels['Previous keys are kept']);

        $fresh = EncryptionAnalysis::run(['env_encrypted' => ['.env.staging.encrypted' => 3000], 'env_mtime' => 2000]);
        $this->assertArrayNotHasKey('Encrypted .env copy is older than .env', collect($fresh['checks'])->pluck('level', 'title'));
    }
}
