<?php

namespace Tests\Feature;

use App\Support\AgentWatchdog;
use Illuminate\Support\Facades\Cache;
use Modules\Settings\Models\AppSetting;
use Tests\TestCase;

/** The agent watchdog: alert once per issue, repeat only after a while, re-arm when the issue is gone, nothing when the agent is off. */
class AgentWatchdogTest extends TestCase
{
    private array $sent = [];

    private ?string $agentBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agentBefore = AppSetting::get('voice_agent_enabled');
        AppSetting::setMany(['voice_agent_enabled' => '1']);
        Cache::forget(AgentWatchdog::MARKERS);
        $this->sent = [];
        AgentWatchdog::$sender = function (array $i) {
            $this->sent[] = $i['key'];
        };
    }

    protected function tearDown(): void
    {
        AgentWatchdog::$sender = null;
        Cache::forget(AgentWatchdog::MARKERS);
        AppSetting::setMany(['voice_agent_enabled' => $this->agentBefore ?? '1']);
        parent::tearDown();
    }

    public function test_marker_logic_sends_once_repeats_late_and_rearms(): void
    {
        $this->runWith(['a']);
        $this->assertSame(['a'], $this->sent);
        $this->runWith(['a']);
        $this->assertSame(['a'], $this->sent, 'not sent twice');

        Cache::put(AgentWatchdog::MARKERS, ['a' => time() - 7 * 3600]);
        $this->runWith(['a']);
        $this->assertSame(['a', 'a'], $this->sent, 'repeated after 6 hours');

        $this->runWith([]); // gone => marker removed
        $this->assertSame([], (array) Cache::get(AgentWatchdog::MARKERS));
        $this->runWith(['a']);
        $this->assertSame(['a', 'a', 'a'], $this->sent, 're-armed');
    }

    public function test_more_than_five_issues_send_five_and_one_summary(): void
    {
        $this->runWith(['a', 'b', 'c', 'd', 'e', 'f', 'g']);
        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'summary'], $this->sent);
    }

    public function test_agent_off_does_nothing(): void
    {
        AppSetting::setMany(['voice_agent_enabled' => '0']);
        $this->runWith(['a']);
        $this->assertSame([], $this->sent);
    }

    public function test_a_broken_check_does_not_stop_the_others(): void
    {
        // issues() on the real checks must return an array even when some check throws (e.g. tables missing).
        $this->assertIsArray(AgentWatchdog::issues());
    }

    /** Runs the real run() against a fixed issue list (checks replaced through the seam). */
    private function runWith(array $keys): void
    {
        AgentWatchdog::$issueSource = fn () => array_map(fn ($k) => ['key' => $k, 'event' => 'system', 'title' => $k, 'detail' => '', 'url' => '/', 'severity' => 'high'], $keys);
        AgentWatchdog::run();
        AgentWatchdog::$issueSource = null;
    }
}
