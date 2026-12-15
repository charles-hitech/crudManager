<?php

namespace Tests\Feature;

use App\Support\ColumnCrypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Settings\Services\ColumnEncryptor;
use Tests\TestCase;

/** Backfill of existing rows on a scratch table (created and dropped here, no real data is touched). */
class ColumnEncryptorTest extends TestCase
{
    private const T = 'zz_column_encrypt_test';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists(self::T);
        Schema::create(self::T, function ($t) {
            $t->id();
            $t->string('email', 255)->nullable()->index();
            $t->string('phone', 100)->nullable();
        });
        DB::table(self::T)->insert([
            ['email' => 'ram@gmail.com', 'phone' => '0299995678'],
            ['email' => 'sita@gmail.com', 'phone' => null],
            ['email' => '', 'phone' => '+61 400 000 111'],
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists(self::T);
        ColumnCrypt::useRegistry(null);
        parent::tearDown();
    }

    public function test_existing_rows_are_encrypted_searchable_by_hash_and_can_be_decrypted_back(): void
    {
        $db = DB::connection();
        $this->assertSame(['total' => 3, 'encrypted' => 0, 'plain' => 2, 'empty' => 1], ColumnEncryptor::stats($db, self::T, 'email'));

        // A dry run changes nothing.
        $this->assertSame(2, ColumnEncryptor::convert($db, self::T, 'email', false, true)['changed']);
        $this->assertSame(2, ColumnEncryptor::stats($db, self::T, 'email')['plain']);

        $r = ColumnEncryptor::convert($db, self::T, 'email');
        $this->assertSame(['changed' => 2, 'failed' => 0], ['changed' => $r['changed'], 'failed' => $r['failed']]);
        $this->assertSame(['total' => 3, 'encrypted' => 2, 'plain' => 0, 'empty' => 1], ColumnEncryptor::stats($db, self::T, 'email'));

        $raw = DB::table(self::T)->where('id', 1)->value('email');
        $this->assertStringStartsWith('enc:v1:', $raw);
        $this->assertSame('ram@gmail.com', ColumnCrypt::decrypt($raw));

        // Exact + domain search through the indexed hash columns.
        [$col, $hash] = ColumnCrypt::searchHash(self::T, 'email', 'RAM@gmail.com');
        $this->assertSame([1], DB::table(self::T)->where($col, $hash)->pluck('id')->all());
        [$col, $hash] = ColumnCrypt::searchHash(self::T, 'email', '@gmail.com');
        $this->assertSame([1, 2], DB::table(self::T)->where($col, $hash)->orderBy('id')->pluck('id')->all());

        // Running again does nothing (resumable / idempotent).
        $this->assertSame(0, ColumnEncryptor::convert($db, self::T, 'email')['changed']);

        // Back to plain text, hashes cleared.
        $this->assertSame(2, ColumnEncryptor::convert($db, self::T, 'email', true)['changed']);
        $this->assertSame('ram@gmail.com', DB::table(self::T)->where('id', 1)->value('email'));
        $this->assertNull(DB::table(self::T)->where('id', 1)->value('email_bidx'));
    }

    public function test_a_column_in_a_unique_index_is_refused(): void
    {
        Schema::table(self::T, fn ($t) => $t->unique('phone', 'zz_phone_unique'));

        $this->expectException(\RuntimeException::class);
        ColumnEncryptor::convert(DB::connection(), self::T, 'phone');
    }
}
