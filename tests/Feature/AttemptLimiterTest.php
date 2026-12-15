<?php

namespace Tests\Feature;

use App\Support\AttemptLimiter;
use App\Support\LoginThrottle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The 5 wrong attempts / 60 second lock rule that guards sign-in, the 2FA codes and the Profile setup code.
 * Array cache from phpunit.xml, time is faked, nothing touches the database.
 */
class AttemptLimiterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_attempts_left_counts_down_from_five(): void
    {
        $this->assertSame(5, AttemptLimiter::attemptsLeft('k'));

        foreach ([4, 3, 2, 1] as $left) {
            $this->assertSame(0, AttemptLimiter::fail('k'), 'no lock before the 5th wrong attempt');
            $this->assertSame($left, AttemptLimiter::attemptsLeft('k'));
        }
    }

    public function test_fifth_wrong_attempt_locks_for_60_seconds(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            AttemptLimiter::fail('k');
        }

        $this->assertSame(60, AttemptLimiter::fail('k'));
        $this->assertSame(60, AttemptLimiter::remaining('k'));
        $this->assertSame(5, AttemptLimiter::attemptsLeft('k'), 'the counter restarts once the lock begins');
    }

    public function test_lock_counts_down_and_ends_after_60_seconds(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            AttemptLimiter::fail('k');
        }

        Carbon::setTestNow(now()->addSeconds(20));
        $this->assertSame(40, AttemptLimiter::remaining('k'));

        Carbon::setTestNow(now()->addSeconds(41));
        $this->assertSame(0, AttemptLimiter::remaining('k'));
    }

    public function test_clear_forgets_the_wrong_attempts(): void
    {
        AttemptLimiter::fail('k');
        AttemptLimiter::fail('k');
        AttemptLimiter::clear('k');

        $this->assertSame(5, AttemptLimiter::attemptsLeft('k'));
    }

    public function test_keys_are_independent(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            AttemptLimiter::fail('2fa-setup:1');
        }

        $this->assertSame(60, AttemptLimiter::remaining('2fa-setup:1'));
        $this->assertSame(0, AttemptLimiter::remaining('2fa-setup:2'));
        $this->assertSame(5, AttemptLimiter::attemptsLeft('2fa-setup:2'));
    }

    public function test_sign_in_throttle_is_this_rule_keyed_by_ip(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            LoginThrottle::fail('203.0.113.9');
        }

        $this->assertSame(60, LoginThrottle::remaining('203.0.113.9'));
        $this->assertSame(0, LoginThrottle::remaining('203.0.113.10'));
        $this->assertSame(60, AttemptLimiter::remaining('login:203.0.113.9'));
    }

    public function test_left_text_is_singular_for_one(): void
    {
        $this->assertSame('1 attempt left', AttemptLimiter::leftText(1));
        $this->assertSame('3 attempts left', AttemptLimiter::leftText(3));
        $this->assertSame('0 attempts left', AttemptLimiter::leftText(0));
    }
}
