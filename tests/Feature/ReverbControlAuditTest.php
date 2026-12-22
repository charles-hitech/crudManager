<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Mockery\MockInterface;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Http\Controllers\ReverbSettingsController;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Reverb start/stop/save are super-admin only and audited (category "reverb"). The logger is mocked: no DB writes. */
class ReverbControlAuditTest extends TestCase
{
    private function request(bool $super): Request
    {
        $user = new class extends User
        {
            public bool $super = false;

            public function isSuperAdmin(): bool
            {
                return $this->super;
            }
        };
        $user->super = $super;
        $user->forceFill(['id' => 5, 'username' => $super ? 'root.admin' : 'plain.user']);

        $request = Request::create('/settings/reverb/stop', 'POST', [], [], [], ['REMOTE_ADDR' => '10.9.8.7']);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_non_super_admin_is_refused_and_the_attempt_is_audited(): void
    {
        $this->mock(ActivityLogger::class, function (MockInterface $m) {
            $m->shouldReceive('log')->times(5)->withArgs(fn ($level, $message, $category, $context, $userId) => $level === 'warning'
                && $category === 'reverb'
                && $context['event'] === 'denied'
                && $context['user'] === 'plain.user'
                && $context['ip'] === '10.9.8.7'
                && $userId === '5');
        });

        foreach (['control' => ['start'], 'control ' => ['stop'], 'test' => [], 'save' => [], 'companies' => []] as $method => $args) {
            $method = trim($method);
            try {
                app(ReverbSettingsController::class)->{$method}($this->request(false), ...$args);
                $this->fail("{$method} should have been refused");
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_super_admin_test_action_is_audited_without_secrets(): void
    {
        config(['broadcasting.default' => 'log']);
        $this->mock(ActivityLogger::class, function (MockInterface $m) {
            $m->shouldReceive('log')->once()->withArgs(fn ($level, $message, $category, $context, $userId) => $category === 'reverb'
                && $context['event'] === 'connection_test'
                && $context['user'] === 'root.admin'
                && ! str_contains(json_encode($context), 'secret'));
        });

        $res = app(ReverbSettingsController::class)->test($this->request(true));

        $this->assertFalse($res->getData(true)['ok']);
    }

    private function superWithPin(?string $sent): Request
    {
        $user = new class extends User
        {
            public function isSuperAdmin(): bool
            {
                return true;
            }
        };
        $user->forceFill(['id' => 6, 'username' => 'root.admin', 'master_password' => '4321']);

        $request = Request::create('/settings/reverb/stop', 'POST', [], [], [], ['REMOTE_ADDR' => '10.9.8.7', 'HTTP_ACCEPT' => 'application/json']);
        if ($sent !== null) {
            $request->headers->set('X-Master-Pin', $sent);
        }
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_start_stop_restart_need_the_master_password(): void
    {
        $events = [];
        $this->mock(ActivityLogger::class, function (MockInterface $m) use (&$events) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('log')->andReturnUsing(function ($level, $message, $category, $context = null) use (&$events) {
                $events[] = $context['event'] ?? $category;
            });
        });

        foreach (['start', 'stop', 'restart'] as $action) {
            foreach ([null, '0000'] as $sent) {   // no PIN, then a wrong PIN
                RateLimiter::clear('master-pin:6'); // wrong PINs are rate limited per user; tested elsewhere
                $res = app(ReverbSettingsController::class)->control($this->superWithPin($sent), $action);

                $this->assertSame(422, $res->getStatusCode(), "{$action} with PIN ".var_export($sent, true).' must be refused');
                $this->assertArrayHasKey('master_password', $res->getData(true)['errors']);
            }
        }
        $this->assertContains('pin_failed', $events);
        $this->assertNotContains('server_start', $events);
        $this->assertNotContains('server_stop', $events);
        $this->assertNotContains('server_restart', $events);
    }
}
