<?php

namespace Tests\Feature;

use App\Support\LoginThrottle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Services\ActivityLogger;
use Tests\TestCase;

/**
 * 5 wrong sign-in attempts block that IP for 60 seconds (App\Support\LoginThrottle, AuthController::login).
 * Uses the array cache from phpunit.xml. Only unknown usernames are submitted, so nothing is written to the database;
 * the activity logger is mocked for the same reason.
 */
class LoginThrottleTest extends TestCase
{
    private const WRONG = ['login' => 'nobody-with-this-name', 'password' => 'wrong-password'];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->mock(ActivityLogger::class)->shouldIgnoreMissing();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_first_four_wrong_attempts_are_ordinary_errors(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->post('/login', self::WRONG)
                ->assertRedirect('/login')
                ->assertSessionHas('login_error', fn ($m) => str_starts_with($m, 'Invalid username/email or password. ') && str_ends_with($m, ' left.'))
                ->assertSessionMissing('login_lock');
        }
        $this->assertSame(0, LoginThrottle::remaining('127.0.0.1'));
        $this->assertSame(1, LoginThrottle::attemptsLeft('127.0.0.1'));
    }

    public function test_fifth_wrong_attempt_locks_the_ip_for_60_seconds(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->post('/login', self::WRONG);
        }

        $this->post('/login', self::WRONG)
            ->assertRedirect('/login')
            ->assertSessionHas('login_lock', 60)
            ->assertSessionHas('login_error', 'Too many failed attempts. Try again in 60 seconds.');
        $this->assertSame(60, LoginThrottle::remaining('127.0.0.1'));
    }

    public function test_attempts_while_locked_are_refused_without_counting(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/login', self::WRONG);
        }

        $this->post('/login', self::WRONG)->assertRedirect('/login')->assertSessionHas('login_lock');
        $this->post('/login', ['login' => '', 'password' => ''])->assertSessionHas('login_lock'); // even an empty form is refused first
        $this->assertSame(LoginThrottle::MAX_ATTEMPTS, LoginThrottle::attemptsLeft('127.0.0.1'), 'refused attempts must not add to the counter');
    }

    public function test_login_page_reports_the_remaining_lock_time(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/login', self::WRONG);
        }
        Carbon::setTestNow(now()->addSeconds(20));

        $this->assertSame(40, LoginThrottle::remaining('127.0.0.1'));
        $this->get('/login')->assertOk()->assertInertia(fn ($page) => $page->where('lockSeconds', 40));
    }

    public function test_lock_ends_after_60_seconds_and_gives_five_fresh_tries(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/login', self::WRONG);
        }
        Carbon::setTestNow(now()->addSeconds(61));

        $this->assertSame(0, LoginThrottle::remaining('127.0.0.1'));
        $this->post('/login', self::WRONG)->assertSessionHas('login_error', fn ($m) => str_starts_with($m, 'Invalid username/email or password. ') && str_ends_with($m, ' left.'));
        $this->assertSame(LoginThrottle::MAX_ATTEMPTS - 1, LoginThrottle::attemptsLeft('127.0.0.1'));
    }

    public function test_another_ip_is_not_blocked(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/login', self::WRONG);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
            ->post('/login', self::WRONG)
            ->assertSessionHas('login_error', fn ($m) => str_starts_with($m, 'Invalid username/email or password. ') && str_ends_with($m, ' left.'))
            ->assertSessionMissing('login_lock');
        $this->assertSame(60, LoginThrottle::remaining('127.0.0.1'));
        $this->assertSame(0, LoginThrottle::remaining('10.20.30.40'));
    }

    public function test_clear_forgets_wrong_attempts(): void
    {
        LoginThrottle::fail('9.9.9.9');
        LoginThrottle::fail('9.9.9.9');
        $this->assertSame(3, LoginThrottle::attemptsLeft('9.9.9.9'));

        LoginThrottle::clear('9.9.9.9');
        $this->assertSame(LoginThrottle::MAX_ATTEMPTS, LoginThrottle::attemptsLeft('9.9.9.9'));
    }
}
