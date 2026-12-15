<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\IpWhitelist;
use Tests\TestCase;

/**
 * Sign-in IP whitelist: reading what an admin typed, validating entries, matching a visitor's IP (single IPs,
 * CIDR ranges, IPv6) and the User helpers. Pure logic on unsaved models, nothing touches the database.
 */
class IpWhitelistTest extends TestCase
{
    public function test_parse_splits_on_lines_commas_and_spaces_and_drops_duplicates(): void
    {
        $this->assertSame(
            ['203.0.113.5', '203.0.113.0/24', '2001:db8::1'],
            IpWhitelist::parse("203.0.113.5\n203.0.113.0/24, 2001:DB8::1 ;; 203.0.113.5\r\n\n"),
        );
        $this->assertSame([], IpWhitelist::parse(''));
        $this->assertSame([], IpWhitelist::parse(null));
        $this->assertSame(['1.1.1.1', '2.2.2.2'], IpWhitelist::parse([' 1.1.1.1 ', '', '2.2.2.2', '1.1.1.1']));
    }

    public function test_validate_accepts_ips_and_ranges(): void
    {
        foreach (['203.0.113.5', '0.0.0.0', '2001:db8::1', '::1', '203.0.113.0/24', '10.0.0.0/8', '203.0.113.5/32', '2001:db8::/32', '::/0'] as $ok) {
            $this->assertTrue(IpWhitelist::validate($ok), "{$ok} should be valid");
        }
    }

    public function test_validate_rejects_bad_entries(): void
    {
        foreach (['', 'abc', '999.1.1.1', '203.0.113', '203.0.113.5/33', '2001:db8::/129', '203.0.113.0/', '203.0.113.0/-1', '203.0.113.0/x', '/24', '203.0.113.5/24/1', 'localhost'] as $bad) {
            $this->assertFalse(IpWhitelist::validate($bad), "{$bad} should be invalid");
        }
    }

    public function test_invalid_lists_only_the_wrong_entries(): void
    {
        $this->assertSame(['nope', '1.2.3.999'], IpWhitelist::invalid(['203.0.113.5', 'nope', '10.0.0.0/8', '1.2.3.999']));
        $this->assertSame([], IpWhitelist::invalid(['203.0.113.5']));
    }

    public function test_an_empty_list_means_no_restriction(): void
    {
        $this->assertTrue(IpWhitelist::matches('203.0.113.5', []));
        $this->assertTrue(IpWhitelist::matches(null, []));
    }

    public function test_single_ip_matches_only_itself(): void
    {
        $list = ['203.0.113.5'];

        $this->assertTrue(IpWhitelist::matches('203.0.113.5', $list));
        $this->assertFalse(IpWhitelist::matches('203.0.113.6', $list));
    }

    public function test_cidr_range_matches_everything_inside_it(): void
    {
        $list = ['203.0.113.0/24'];

        $this->assertTrue(IpWhitelist::matches('203.0.113.0', $list));
        $this->assertTrue(IpWhitelist::matches('203.0.113.255', $list));
        $this->assertFalse(IpWhitelist::matches('203.0.114.1', $list));
    }

    public function test_ipv6_single_and_range(): void
    {
        $this->assertTrue(IpWhitelist::matches('2001:db8::1', ['2001:db8::1']));
        $this->assertFalse(IpWhitelist::matches('2001:db8::2', ['2001:db8::1']));
        $this->assertTrue(IpWhitelist::matches('2001:db8:abcd::5', ['2001:db8::/32']));
        $this->assertFalse(IpWhitelist::matches('2001:db9::1', ['2001:db8::/32']));
    }

    public function test_ipv4_and_ipv6_entries_do_not_mix_up(): void
    {
        $this->assertFalse(IpWhitelist::matches('203.0.113.5', ['2001:db8::/32']));
        $this->assertFalse(IpWhitelist::matches('2001:db8::1', ['203.0.113.0/24']));
    }

    public function test_one_match_in_a_longer_list_is_enough(): void
    {
        $list = ['10.0.0.1', '192.168.1.0/24', '2001:db8::1'];

        $this->assertTrue(IpWhitelist::matches('192.168.1.77', $list));
        $this->assertFalse(IpWhitelist::matches('172.16.0.1', $list));
    }

    public function test_a_missing_or_garbage_visitor_ip_never_matches_a_real_list(): void
    {
        $this->assertFalse(IpWhitelist::matches(null, ['203.0.113.5']));
        $this->assertFalse(IpWhitelist::matches('', ['203.0.113.5']));
        $this->assertFalse(IpWhitelist::matches('not-an-ip', ['203.0.113.5']));
    }

    // ------------------------------------------------------------------ User helpers

    private function user(?array $ips): User
    {
        return (new User)->forceFill(['allowed_ips' => $ips]);
    }

    public function test_user_without_a_list_can_sign_in_from_anywhere(): void
    {
        foreach ([null, []] as $none) {
            $user = $this->user($none);
            $this->assertFalse($user->hasIpRestriction());
            $this->assertTrue($user->ipAllowed('198.51.100.9'));
        }
    }

    public function test_user_with_a_list_is_limited_to_it(): void
    {
        $user = $this->user(['203.0.113.5', '198.51.100.0/24']);

        $this->assertTrue($user->hasIpRestriction());
        $this->assertTrue($user->ipAllowed('203.0.113.5'));
        $this->assertTrue($user->ipAllowed('198.51.100.200'));
        $this->assertFalse($user->ipAllowed('203.0.113.6'));
        $this->assertFalse($user->ipAllowed(null));
    }

    public function test_user_message_names_the_ip_so_it_can_be_sent_to_the_admin(): void
    {
        $msg = $this->user(['203.0.113.5'])->ipBlockedMessage('198.51.100.9');

        $this->assertStringContainsString('198.51.100.9', $msg);
        $this->assertStringContainsString('Ask an administrator', $msg);
    }

    public function test_bad_values_stored_in_the_column_are_ignored(): void
    {
        $user = $this->user(['', 5, '203.0.113.5']);

        $this->assertSame(['203.0.113.5'], $user->allowedIpList());
    }

    public function test_the_list_is_stored_as_json_in_the_column(): void
    {
        $user = $this->user(['203.0.113.5', '10.0.0.0/8']);

        $this->assertSame('["203.0.113.5","10.0.0.0\/8"]', $user->getAttributes()['allowed_ips']);
    }
}
