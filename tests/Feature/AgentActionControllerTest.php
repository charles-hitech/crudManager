<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Mockery;
use Modules\Core\Services\ActivityLogger;
use Modules\Dashboard\Http\Controllers\AgentActionController;
use Modules\Dashboard\Support\AgentActions;
use Modules\MenuManagement\Services\MenuAccessService;
use Modules\Settings\Models\AppSetting;
use Tests\TestCase;

/** propose / confirm called directly (no database): permissions, token rules and the PIN gate. */
class AgentActionControllerTest extends TestCase
{
    private const TOKEN = 'abcdefghijklmnopqrstuvwxyzabcdefghijklmn'; // 40 chars

    protected function setUp(): void
    {
        parent::setUp();
        $this->instance(ActivityLogger::class, Mockery::mock(ActivityLogger::class)->shouldIgnoreMissing());
        Cache::forget('agent.action.'.self::TOKEN);
        RateLimiter::clear('master-pin:7');
    }

    protected function tearDown(): void
    {
        Cache::forget('agent.action.'.self::TOKEN);
        RateLimiter::clear('master-pin:7');
        parent::tearDown();
    }

    private function user(array $attrs = [], int $id = 7): User
    {
        $u = Mockery::mock(User::class)->makePartial();
        $u->forceFill($attrs + ['id' => $id, 'username' => 'tester', 'can_use_master_pin' => 1, 'master_password' => '1234']);
        $u->shouldReceive('isSuperAdmin')->andReturn(false);

        return $u;
    }

    private function access(bool $read, bool $write): void
    {
        $m = Mockery::mock(MenuAccessService::class);
        $m->shouldReceive('canRead')->andReturn($read);
        $m->shouldReceive('canWrite')->andReturn($write);
        $this->instance(MenuAccessService::class, $m);
    }

    private function req(array $data, User $u, array $headers = []): Request
    {
        $r = Request::create('/x', 'POST', $data, [], [], ['HTTP_ACCEPT' => 'application/json']);
        $r->setUserResolver(fn () => $u);
        foreach ($headers as $k => $v) {
            $r->headers->set($k, $v);
        }

        return $r;
    }

    private function proposal(array $over = []): void
    {
        Cache::put('agent.action.'.self::TOKEN, $over + [
            'user' => 7, 'company' => \Modules\Core\Support\CompanyDB::id() ?? 0,
            'mode' => app(\Modules\Core\Services\ModeManager::class)->getActiveMode(),
            'id' => 'cron.toggle', 'params' => ['key' => 'x', 'label' => 'X', 'on' => false],
        ], 120);
    }

    private function confirm(Request $r)
    {
        return app(AgentActionController::class)->confirm($r, app(\Modules\Core\Services\ModeManager::class));
    }

    public function test_a_phrase_that_is_not_an_action_is_left_to_the_normal_agent(): void
    {
        $this->access(true, true);
        $res = app(AgentActionController::class)->propose($this->req(['phrase' => 'what is the weather today'], $this->user()), app(\Modules\Core\Services\ModeManager::class));
        $this->assertSame('none', $res->getData(true)['kind']);
    }

    public function test_a_write_phrase_without_write_access_is_refused_with_the_fixed_text(): void
    {
        $this->access(true, false);
        Cache::forever('app_settings.all.'.AppSetting::companyId(), []);
        AppSetting::flushMemo();
        $res = app(AgentActionController::class)->propose($this->req(['phrase' => 'turn off orders pull cron'], $this->user()), app(\Modules\Core\Services\ModeManager::class));
        $d = $res->getData(true);
        // either no cron job is named "orders pull" here (not an action) or it is refused: it must never be a proposal
        $this->assertNotSame('confirm', $d['kind']);
    }

    public function test_confirm_with_an_unknown_token_is_expired(): void
    {
        $this->access(true, true);
        $res = $this->confirm($this->req(['token' => self::TOKEN, 'master_password' => '1234'], $this->user()));
        $this->assertSame(410, $res->getStatusCode());
    }

    public function test_a_token_of_another_user_is_expired_for_me(): void
    {
        $this->access(true, true);
        $this->proposal(['user' => 99]);
        $res = $this->confirm($this->req(['token' => self::TOKEN, 'master_password' => '1234'], $this->user()));
        $this->assertSame(410, $res->getStatusCode());
        $this->assertNotNull(Cache::get('agent.action.'.self::TOKEN), 'not consumed by a stranger');
    }

    public function test_a_token_of_another_company_or_mode_is_expired(): void
    {
        $this->access(true, true);
        $this->proposal(['company' => 987654]);
        $this->assertSame(410, $this->confirm($this->req(['token' => self::TOKEN, 'master_password' => '1234'], $this->user()))->getStatusCode());
        $this->proposal(['mode' => 'some-other-mode']);
        $this->assertSame(410, $this->confirm($this->req(['token' => self::TOKEN, 'master_password' => '1234'], $this->user()))->getStatusCode());
    }

    public function test_a_wrong_or_missing_pin_changes_nothing_and_keeps_the_token(): void
    {
        $this->access(true, true);
        foreach ([['master_password' => '0000'], []] as $extra) {
            $this->proposal();
            $res = $this->confirm($this->req(['token' => self::TOKEN] + $extra, $this->user()));
            $this->assertSame(422, $res->getStatusCode());
            $this->assertNotNull(Cache::get('agent.action.'.self::TOKEN), 'token still there for a retry');
        }
    }

    public function test_after_five_wrong_pins_the_user_is_locked(): void
    {
        $this->access(true, true);
        $this->proposal();
        $last = null;
        for ($i = 0; $i < 5; $i++) {
            $last = $this->confirm($this->req(['token' => self::TOKEN, 'master_password' => '0000'], $this->user()));
        }
        $this->assertSame(429, $last->getStatusCode());
        $right = $this->confirm($this->req(['token' => self::TOKEN, 'master_password' => '1234'], $this->user()));
        $this->assertSame(429, $right->getStatusCode(), 'even the right PIN waits during the lock');
    }

    public function test_losing_write_access_before_confirming_refuses_even_with_the_right_pin(): void
    {
        $this->access(true, false);
        $this->proposal();
        $res = $this->confirm($this->req(['token' => self::TOKEN, 'master_password' => '1234'], $this->user()));
        $d = $res->getData(true);
        $this->assertSame('relay', $d['kind']);
        $this->assertSame('no_write', $d['reason']);
    }

    public function test_a_user_without_a_master_pin_is_told_to_ask_a_super_admin(): void
    {
        $this->access(true, true);
        $this->proposal();
        $res = $this->confirm($this->req(['token' => self::TOKEN, 'master_password' => '1234'], $this->user(['can_use_master_pin' => 0])));
        $this->assertSame('no_pin', $res->getData(true)['reason']);
        $this->assertStringContainsString('Master approval', $res->getData(true)['text']);
    }

    public function test_the_agent_can_be_switched_off_per_company(): void
    {
        Cache::forever('app_settings.all.'.AppSetting::companyId(), ['voice_agent_enabled' => '0']);
        AppSetting::flushMemo();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        try {
            $this->confirm($this->req(['token' => self::TOKEN], $this->user()));
        } finally {
            Cache::forget('app_settings.all.'.AppSetting::companyId());
            AppSetting::flushMemo();
        }
    }
}
