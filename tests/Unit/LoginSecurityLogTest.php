<?php

namespace Tests\Unit;

use App\Support\LoginSecurityLog;
use PHPUnit\Framework\TestCase;

/** Browser details shown on the Login Security page, and the event names the recorder uses. */
class LoginSecurityLogTest extends TestCase
{
    public function test_describe_reads_browser_os_and_device(): void
    {
        $chrome = LoginSecurityLog::describe('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36');
        $this->assertSame(['browser' => 'Chrome', 'os' => 'Windows', 'device' => 'desktop'], $chrome);

        $phone = LoginSecurityLog::describe('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1');
        $this->assertSame('Safari', $phone['browser']);
        $this->assertSame('mobile', $phone['device']);

        $this->assertSame('bot', LoginSecurityLog::describe('python-requests/2.31')['device']);
        $this->assertSame('unknown', LoginSecurityLog::describe('')['device']);
    }

    public function test_every_event_has_a_label_and_the_failed_steps_map_to_events(): void
    {
        foreach (LoginSecurityLog::ATTEMPTS as $e) {
            $this->assertArrayHasKey($e, LoginSecurityLog::EVENTS);
        }
        $this->assertSame('unknown_user', LoginSecurityLog::eventFor('password', null));
        $this->assertSame('wrong_2fa', LoginSecurityLog::eventFor('2fa', null));
        $this->assertSame('ip_not_allowed', LoginSecurityLog::eventFor('ip', null));
    }
}
