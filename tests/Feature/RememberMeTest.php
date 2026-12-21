<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RememberMeTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Remember Tester',
            'username' => 'remember_tester',
            'email' => 'remember.tester@example.test',
            'password' => Hash::make('secret-pass-123'),
            'role' => 'superadmin',
            'is_active' => true,
        ]);
    }

    private function recallerCookie($response)
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if (str_starts_with($cookie->getName(), 'remember_web_')) {
                return $cookie;
            }
        }

        return null;
    }

    public function test_remember_cookie_lasts_30_days(): void
    {
        $this->makeUser();

        $response = $this->withoutMiddleware(\App\Http\Middleware\ValidateCsrfToken::class)
            ->post('/login', ['login' => 'remember_tester', 'password' => 'secret-pass-123', 'remember' => true]);

        $cookie = $this->recallerCookie($response);
        $this->assertNotNull($cookie, 'recaller cookie was not issued');
        $days = ($cookie->getExpiresTime() - time()) / 86400;
        $this->assertEqualsWithDelta(30, $days, 0.01);
    }

    /** @dataProvider daysProvider */
    public function test_days_follow_the_general_setting(string $setting, float $expected): void
    {
        \Modules\Settings\Models\AppSetting::setMany(['remember_days' => $setting]);
        $this->makeUser();

        $response = $this->withoutMiddleware(\App\Http\Middleware\ValidateCsrfToken::class)
            ->post('/login', ['login' => 'remember_tester', 'password' => 'secret-pass-123', 'remember' => true]);

        $cookie = $this->recallerCookie($response);
        $this->assertNotNull($cookie);
        $this->assertEqualsWithDelta($expected, ($cookie->getExpiresTime() - time()) / 86400, 0.01);
    }

    public static function daysProvider(): array
    {
        return ['seven' => ['7', 7], 'blank = default' => ['', 30], 'garbage = default' => ['abc', 30], 'clamped to 365' => ['9999', 365], 'zero = default' => ['0', 30]];
    }

    public function test_login_page_shows_the_configured_days(): void
    {
        \Modules\Settings\Models\AppSetting::setMany(['remember_days' => '14']);

        $this->get('/login')->assertOk()->assertSee('"rememberDays":14', false);
    }

    public function test_no_remember_cookie_when_unticked(): void
    {
        $this->makeUser();

        $response = $this->withoutMiddleware(\App\Http\Middleware\ValidateCsrfToken::class)
            ->post('/login', ['login' => 'remember_tester', 'password' => 'secret-pass-123']);

        $this->assertNull($this->recallerCookie($response));
    }

    public function test_recaller_cookie_signs_in_without_a_session(): void
    {
        $user = $this->makeUser();

        $response = $this->withoutMiddleware(\App\Http\Middleware\ValidateCsrfToken::class)
            ->post('/login', ['login' => 'remember_tester', 'password' => 'secret-pass-123', 'remember' => true]);
        $cookie = $this->recallerCookie($response);
        $this->assertNotNull($cookie);

        // Fresh "browser": no session cookie, only the remember cookie (array session driver starts empty).
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());

        $this->get('/login')->assertRedirect(); // guests-only page bounces a signed-in user away
        $this->assertAuthenticatedAs($user->fresh());
    }
}
