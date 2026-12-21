<?php

namespace Tests\Unit;

use App\Support\LoginBlocklist;
use App\Support\LoginPolicy;
use PHPUnit\Framework\TestCase;

/** Defaults and rules of the sign-in protection numbers; local / private IPs are never auto-blocked. */
class LoginPolicyTest extends TestCase
{
    public function test_defaults_are_five_and_ten_when_nothing_is_stored(): void
    {
        $this->assertSame(5, LoginPolicy::LOCK_DEFAULT);
        $this->assertSame(10, LoginPolicy::BLOCK_DEFAULT);
        $this->assertGreaterThan(LoginPolicy::LOCK_DEFAULT, LoginPolicy::BLOCK_DEFAULT);
    }

    public function test_local_blocking_switch_key_and_default(): void
    {
        $this->assertSame('login_block_local', LoginPolicy::LOCAL_KEY);
        $this->assertTrue(method_exists(LoginPolicy::class, 'blockLocal'));
    }

    public function test_local_and_private_ips_are_protected_public_ones_are_not(): void
    {
        foreach (['127.0.0.1', '::1', '10.0.0.5', '192.168.1.20', '172.16.0.9'] as $ip) {
            $this->assertTrue(LoginBlocklist::isProtected($ip), $ip);
        }
        foreach (['203.0.113.7', '8.8.8.8', '2606:4700::1111'] as $ip) {
            $this->assertFalse(LoginBlocklist::isProtected($ip), $ip);
        }
    }
}
