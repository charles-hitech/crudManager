<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceTwoFactor;
use App\Models\User;
use Illuminate\Http\Request;
use Modules\Settings\Models\AppSetting;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Company-wide "require two-factor" + the per-user policy (default / exempt / off). */
class TwoFactorPolicyTest extends TestCase
{
    private ?string $before = null;

    private array $rulesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = AppSetting::get('require_two_factor');
        foreach (['allow_master_pin', 'allow_two_factor', 'allow_ip_restriction'] as $k) {
            $this->rulesBefore[$k] = AppSetting::get($k) ?? '1';
        }
    }

    protected function tearDown(): void
    {
        AppSetting::setMany(['require_two_factor' => $this->before ?? '0'] + $this->rulesBefore);
        parent::tearDown();
    }

    private function require(bool $on): void
    {
        AppSetting::setMany(['require_two_factor' => $on ? '1' : '0']);
    }

    private function user(string $policy = 'default', bool $twoFactor = false): User
    {
        $u = new User;
        $u->forceFill(['id' => 992, 'username' => 'tf', 'two_factor_policy' => $policy]);
        if ($twoFactor) {
            $u->forceFill(['two_factor_secret' => 'ABCDEF234567', 'two_factor_confirmed_at' => now()]);
        }

        return $u;
    }

    private function pass(User $u, string $path, bool $json = false): Response
    {
        $req = Request::create($path, 'GET', [], [], [], $json ? ['HTTP_ACCEPT' => 'application/json'] : []);
        $req->setUserResolver(fn () => $u);

        return (new EnforceTwoFactor)->handle($req, fn () => response('ok'));
    }

    public function test_required_depends_on_policy_and_company_switch(): void
    {
        $this->require(true);
        $this->assertTrue($this->user('default')->twoFactorRequired());
        $this->assertFalse($this->user('exempt')->twoFactorRequired());
        $this->assertFalse($this->user('off')->twoFactorRequired());
        $this->require(false);
        $this->assertFalse($this->user('default')->twoFactorRequired());
    }

    public function test_available_unless_policy_is_off(): void
    {
        $this->assertTrue($this->user('default')->twoFactorAvailable());
        $this->assertTrue($this->user('exempt')->twoFactorAvailable());
        $this->assertFalse($this->user('off')->twoFactorAvailable());
    }

    public function test_user_without_two_factor_is_sent_to_profile_but_profile_and_logout_stay_open(): void
    {
        $this->require(true);
        $u = $this->user();
        $r = $this->pass($u, '/orders');
        $this->assertSame(302, $r->getStatusCode());
        $this->assertStringEndsWith('/profile#security', $r->headers->get('Location'));
        foreach (['/profile', '/profile/two-factor/confirm', '/logout', '/notifications', '/broadcasting/auth'] as $p) {
            $this->assertSame(200, $this->pass($u, $p)->getStatusCode(), $p);
        }
    }

    public function test_json_gets_403(): void
    {
        $this->require(true);
        $r = $this->pass($this->user(), '/orders/list', true);
        $this->assertSame(403, $r->getStatusCode());
        $this->assertTrue(json_decode($r->getContent(), true)['two_factor_required']);
    }

    public function test_user_with_two_factor_exempt_or_switch_off_passes(): void
    {
        $this->require(true);
        $this->assertSame(200, $this->pass($this->user('default', true), '/orders')->getStatusCode());
        $this->assertSame(200, $this->pass($this->user('exempt'), '/orders')->getStatusCode());
        $this->require(false);
        $this->assertSame(200, $this->pass($this->user(), '/orders')->getStatusCode());
    }

    public function test_rules_default_to_on_and_off_only_for_zero(): void
    {
        AppSetting::setMany(['allow_ip_restriction' => '1', 'allow_master_pin' => '0']);
        $this->assertTrue(AppSetting::ruleOn('allow_ip_restriction'));
        $this->assertFalse(AppSetting::ruleOn('allow_master_pin'));
    }

    public function test_two_factor_rule_off_hides_it_and_never_requires_it_but_keeps_an_existing_setup(): void
    {
        $this->require(true);
        AppSetting::setMany(['allow_two_factor' => '0']);
        $this->assertFalse($this->user()->twoFactorRequired());
        $this->assertFalse($this->user()->twoFactorAvailable());
        $this->assertTrue($this->user('default', true)->twoFactorAvailable(), 'an existing setup stays manageable');
        $this->assertSame(200, $this->pass($this->user(), '/orders')->getStatusCode());
    }
}
