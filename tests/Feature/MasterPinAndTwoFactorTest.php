<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireMasterPin;
use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Services\ActivityLogger;
use Tests\TestCase;

/**
 * Master password (PIN) guard and two-factor helpers. Works on unsaved User models, the array cache from
 * phpunit.xml and a mocked activity logger, so nothing is written to the database.
 */
class MasterPinAndTwoFactorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->mock(ActivityLogger::class)->shouldIgnoreMissing();
    }

    /** A user that never touches the database (saveQuietly is a no-op). */
    private function user(array $attrs = []): User
    {
        $user = new class extends User
        {
            public function saveQuietly(array $options = []): bool
            {
                return true;
            }
        };
        // can_use_master_pin: a super admin allowed the master password (the default for these tests; see the not-allowed tests below)
        $user->forceFill(['id' => 991, 'username' => 'tester'] + $attrs + ['can_use_master_pin' => true]);

        return $user;
    }

    private function request(User $user, array $input = [], array $headers = []): Request
    {
        $request = Request::create('/settings/cron', 'POST', $input, [], [], ['HTTP_ACCEPT' => 'application/json']);
        foreach ($headers as $k => $v) {
            $request->headers->set($k, $v);
        }
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    // ------------------------------------------------------------------ model

    public function test_master_password_and_two_factor_columns_are_encrypted_in_the_row(): void
    {
        $user = $this->user(['master_password' => '482915', 'two_factor_secret' => 'ABCDEF234567']);

        $this->assertNotSame('482915', $user->getAttributes()['master_password']);
        $this->assertNotSame('ABCDEF234567', $user->getAttributes()['two_factor_secret']);
        $this->assertSame('482915', $user->master_password);
        $this->assertSame('ABCDEF234567', $user->two_factor_secret);
        // Neither is ever serialised to the front end.
        $this->assertArrayNotHasKey('master_password', $user->toArray());
        $this->assertArrayNotHasKey('two_factor_secret', $user->toArray());
    }

    public function test_master_password_is_exactly_four_digits(): void
    {
        $this->assertTrue($this->user(['master_password' => '1234'])->hasMasterPin());
        $this->assertTrue($this->user(['master_password' => '0000'])->hasMasterPin());

        // Anything else counts as "not set" (an older 5-6 digit PIN must be replaced by a 4 digit one).
        foreach (['', '123', '12345', '123456', '12a4', ' 123'] as $bad) {
            $this->assertFalse($this->user(['master_password' => $bad])->hasMasterPin(), "'{$bad}' must not count as a PIN");
        }
        $this->assertFalse($this->user()->hasMasterPin());
    }

    public function test_two_factor_is_only_on_once_confirmed(): void
    {
        $this->assertFalse($this->user()->hasTwoFactor());
        $this->assertFalse($this->user(['two_factor_secret' => 'ABCDEF234567'])->hasTwoFactor()); // setup not confirmed
        $this->assertTrue($this->user(['two_factor_secret' => 'ABCDEF234567', 'two_factor_confirmed_at' => now()])->hasTwoFactor());
    }

    // ------------------------------------------------------------------ master PIN

    public function test_no_pin_set_is_refused_with_a_hint(): void
    {
        $response = RequireMasterPin::verify($this->request($this->user(), ['master_password' => '1234']));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Set a master password', $response->getContent());
    }

    public function test_right_pin_passes_from_input_or_header(): void
    {
        $user = $this->user(['master_password' => '1234']);

        $this->assertNull(RequireMasterPin::verify($this->request($user, ['master_password' => '1234'])));
        $this->assertNull(RequireMasterPin::verify($this->request($user, [], ['X-Master-Pin' => '1234'])));
    }

    public function test_wrong_or_missing_pin_is_refused(): void
    {
        $user = $this->user(['master_password' => '1234']);

        $this->assertSame(422, RequireMasterPin::verify($this->request($user, ['master_password' => '9999']))->getStatusCode());
        $this->assertSame(422, RequireMasterPin::verify($this->request($user))->getStatusCode());
    }

    public function test_five_wrong_pins_lock_even_the_right_one_for_a_while(): void
    {
        $user = $this->user(['master_password' => '1234']);

        for ($i = 0; $i < 5; $i++) {
            RequireMasterPin::verify($this->request($user, ['master_password' => '0000']));
        }

        $response = RequireMasterPin::verify($this->request($user, ['master_password' => '1234']));
        $this->assertSame(429, $response->getStatusCode());
    }

    public function test_fetch_callers_get_the_refusal_under_errors_master_password(): void
    {
        // The migrations panel calls the PIN-guarded endpoints with fetch() and reads errors.master_password.
        $noPin = RequireMasterPin::verify($this->request($this->user(), ['master_password' => '1234']));
        $wrong = RequireMasterPin::verify($this->request($this->user(['master_password' => '1234']), ['master_password' => '0000']));

        foreach ([$noPin, $wrong] as $response) {
            $this->assertSame(422, $response->getStatusCode());
            $body = json_decode($response->getContent(), true);
            $this->assertFalse($body['success']);
            $this->assertNotEmpty($body['errors']['master_password'][0]);
        }
        $this->assertStringContainsString('Set a master password first', json_decode($noPin->getContent(), true)['errors']['master_password'][0]);
    }

    public function test_wrong_pin_says_how_many_attempts_are_left(): void
    {
        $user = $this->user(['master_password' => '1234']);

        foreach ([4, 3, 2, 1] as $left) {
            $body = RequireMasterPin::verify($this->request($user, ['master_password' => '0000']))->getContent();
            $this->assertStringContainsString($left === 1 ? '1 attempt left' : "{$left} attempts left", $body);
        }
    }

    public function test_the_fifth_wrong_pin_answers_with_the_lock_seconds(): void
    {
        $user = $this->user(['master_password' => '1234']);

        for ($i = 0; $i < 4; $i++) {
            RequireMasterPin::verify($this->request($user, ['master_password' => '0000']));
        }
        $response = RequireMasterPin::verify($this->request($user, ['master_password' => '0000']));

        $this->assertSame(429, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/Try again in \d+ seconds/', $response->getContent());
    }

    public function test_a_right_pin_clears_the_wrong_attempts(): void
    {
        $user = $this->user(['master_password' => '1234']);

        for ($i = 0; $i < 4; $i++) {
            RequireMasterPin::verify($this->request($user, ['master_password' => '0000']));
        }
        $this->assertNull(RequireMasterPin::verify($this->request($user, ['master_password' => '1234'])));

        // Counter was reset, so four more wrong ones still do not lock.
        for ($i = 0; $i < 4; $i++) {
            RequireMasterPin::verify($this->request($user, ['master_password' => '0000']));
        }
        $this->assertNull(RequireMasterPin::verify($this->request($user, ['master_password' => '1234'])));
    }

    public function test_middleware_skips_when_the_listed_field_matches(): void
    {
        $user = $this->user(['master_password' => '1234']);
        $next = fn () => response('ok');
        $mw = new RequireMasterPin;

        // "action=test" is free (Company database > Test connection), anything else needs the PIN.
        $this->assertSame('ok', $mw->handle($this->request($user, ['action' => 'test']), $next, 'action=test')->getContent());
        $this->assertSame(422, $mw->handle($this->request($user, ['action' => 'move']), $next, 'action=test')->getStatusCode());
        $this->assertSame('ok', $mw->handle($this->request($user, ['action' => 'move', 'master_password' => '1234']), $next, 'action=test')->getContent());
    }

    // ------------------------------------------------------------------ two-factor

    public function test_current_code_is_accepted_once_only(): void
    {
        $user = $this->user();
        $secret = TwoFactor::newSecret();
        $code = \App\Support\Totp::code($secret, \App\Support\Totp::step());

        $this->assertTrue(TwoFactor::verify($user, $secret, $code));
        $this->assertFalse(TwoFactor::verify($user, $secret, $code), 'the same code must not work twice');
    }

    public function test_wrong_and_malformed_codes_are_refused(): void
    {
        $user = $this->user();
        $secret = TwoFactor::newSecret();

        // 000000 could in theory be the right code (3 of 1,000,000 in the time window); skip it if it is.
        if (\App\Support\Totp::code($secret, \App\Support\Totp::step()) !== '000000') {
            $this->assertFalse(TwoFactor::verify($user, $secret, '000000'));
        }
        $this->assertFalse(TwoFactor::verify($user, $secret, ''));
        $this->assertFalse(TwoFactor::verify($user, $secret, '12345'));
        $this->assertFalse(TwoFactor::verify($user, $secret, 'abcdef'));
    }

    public function test_code_with_a_space_is_accepted(): void
    {
        $user = $this->user();
        $secret = TwoFactor::newSecret();
        $code = \App\Support\Totp::code($secret, \App\Support\Totp::step());

        $this->assertTrue(TwoFactor::verify($user, $secret, substr($code, 0, 3).' '.substr($code, 3)));
    }

    public function test_recovery_codes_work_once(): void
    {
        $codes = TwoFactor::newRecoveryCodes();
        $this->assertCount(TwoFactor::RECOVERY_COUNT, $codes);
        $this->assertCount(TwoFactor::RECOVERY_COUNT, array_unique($codes));
        $this->assertMatchesRegularExpression('/^[a-z0-9]{5}-[a-z0-9]{5}$/', $codes[0]);

        $user = $this->user(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => $codes]);

        $this->assertTrue(TwoFactor::check($user, strtoupper($codes[0])), 'case does not matter');
        $this->assertFalse(TwoFactor::check($user, $codes[0]), 'a used code is gone');
        $this->assertTrue(TwoFactor::check($user, $codes[1]));
        $this->assertFalse(TwoFactor::check($user, 'zzzzz-zzzzz'));
    }

    public function test_check_is_false_when_two_factor_is_off(): void
    {
        $user = $this->user(['two_factor_recovery_codes' => ['aaaaa-bbbbb']]);

        $this->assertFalse(TwoFactor::check($user, 'aaaaa-bbbbb'));
    }

    public function test_qr_code_is_an_inline_svg_for_the_users_email(): void
    {
        $user = $this->user(['email' => 'tester@example.com']);
        $secret = TwoFactor::newSecret();

        $url = TwoFactor::otpUrl($user, $secret);
        $this->assertStringStartsWith('otpauth://totp/', $url);
        $this->assertStringContainsString($secret, $url);

        $uri = TwoFactor::qrDataUri($url);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $uri);
        $this->assertStringContainsString('<svg', base64_decode(substr($uri, strlen('data:image/svg+xml;base64,'))));
    }

    public function test_a_user_the_super_admin_has_not_allowed_cannot_use_the_master_password(): void
    {
        $user = $this->user(['master_password' => '1234', 'can_use_master_pin' => false]);

        $this->assertFalse($user->canUseMasterPin());
        $response = RequireMasterPin::verify($this->request($user, ['master_password' => '1234']));
        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('not enabled for your account', json_decode($response->getContent(), true)['errors']['master_password'][0]);
    }

    public function test_allowing_the_master_password_lets_the_user_through(): void
    {
        $user = $this->user(['master_password' => '1234', 'can_use_master_pin' => true]);

        $this->assertTrue($user->canUseMasterPin());
        $this->assertNull(RequireMasterPin::verify($this->request($user, ['master_password' => '1234'])));
    }

    public function test_a_super_admin_always_has_the_master_password(): void
    {
        $role = new \App\Models\Role;
        $role->forceFill(['is_super' => true]);
        $user = $this->user(['can_use_master_pin' => false]);
        $user->setRelation('roleModel', $role);

        $this->assertTrue($user->canUseMasterPin());
    }
}
