<?php

namespace Tests\Feature;

use App\Support\ColumnCrypt;
use Tests\TestCase;

class ColumnCryptTest extends TestCase
{
    protected function tearDown(): void
    {
        ColumnCrypt::useRegistry(null);
        parent::tearDown();
    }

    public function test_encrypt_round_trip_is_prefixed_idempotent_and_plain_passes_through(): void
    {
        $c = ColumnCrypt::encrypt('ram@gmail.com');

        $this->assertStringStartsWith('enc:v1:', $c);
        $this->assertStringNotContainsString('ram@gmail.com', $c);
        $this->assertSame($c, ColumnCrypt::encrypt($c), 'never encrypted twice');
        $this->assertSame('ram@gmail.com', ColumnCrypt::decrypt($c));
        $this->assertSame('plain text', ColumnCrypt::decrypt('plain text'));
        $this->assertNull(ColumnCrypt::decrypt(null));
        $this->assertSame('', ColumnCrypt::encrypt(''));
    }

    public function test_blind_index_is_stable_and_ignores_case_spaces_and_phone_punctuation(): void
    {
        $a = ColumnCrypt::hashes('customers', 'email', ' Ram@Gmail.com ');
        $b = ColumnCrypt::hashes('customers', 'email', 'ram@gmail.com');
        $this->assertSame($a, $b);
        $this->assertSame(['email_bidx', 'email_bidx_dom'], array_keys($a));

        $p1 = ColumnCrypt::hashes('warehouses', 'phone', '+61 (2) 9999-5678');
        $p2 = ColumnCrypt::hashes('warehouses', 'phone', '61299995678');
        $this->assertSame($p1, $p2);
        $this->assertSame(['phone_bidx', 'phone_bidx_l4'], array_keys($p1));
    }

    public function test_search_hash_matches_exact_domain_and_last_four_digits(): void
    {
        $row = ColumnCrypt::hashes('customers', 'email', 'ram@gmail.com');
        [$col, $h] = ColumnCrypt::searchHash('customers', 'email', 'RAM@gmail.com');
        $this->assertSame($row[$col], $h);
        [$col, $h] = ColumnCrypt::searchHash('customers', 'email', '@gmail.com');
        $this->assertSame('email_bidx_dom', $col);
        $this->assertSame($row['email_bidx_dom'], $h);

        $ph = ColumnCrypt::hashes('warehouses', 'phone', '0299995678');
        [$col, $h] = ColumnCrypt::searchHash('warehouses', 'phone', '5678');
        $this->assertSame('phone_bidx_l4', $col);
        $this->assertSame($ph['phone_bidx_l4'], $h);
        $this->assertNull(ColumnCrypt::searchHash('warehouses', 'phone', '  '));
    }

    public function test_mask_hides_most_of_a_value(): void
    {
        $this->assertSame('r***@gmail.com', ColumnCrypt::mask('email', 'ram@gmail.com'));
        $this->assertSame('*** 5678', ColumnCrypt::mask('phone', '+61 (2) 9999-5678'));
        $this->assertSame('S***', ColumnCrypt::mask('text', 'Sita'));
        $this->assertSame('', ColumnCrypt::mask('text', ' '));
    }
}
