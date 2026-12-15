<?php

namespace Tests\Feature;

use Modules\Dashboard\Support\AdminReport;
use Tests\TestCase;

/** The agent's System Monitor verdict: healthy, needs attention, problem. */
class AdminReportTest extends TestCase
{
    private function verdict(array $over = []): array
    {
        $m = $over + [
            'scheduler' => 'running', 'disk' => 40.0, 'memory' => 50.0, 'cpu' => 10.0,
            'mysql' => ['percent' => 10.0], 'cron_problems' => 0, 'security_alerts' => 0,
        ];
        $method = new \ReflectionMethod(AdminReport::class, 'verdict');
        $method->setAccessible(true);

        return $method->invoke(new AdminReport(), $m);
    }

    public function test_everything_fine_is_healthy(): void
    {
        $this->assertSame('ok', $this->verdict()['level']);
        $this->assertSame([], $this->verdict()['reasons']);
    }

    public function test_stopped_scheduler_or_full_disk_is_a_problem(): void
    {
        $this->assertSame('bad', $this->verdict(['scheduler' => 'stopped'])['level']);
        $v = $this->verdict(['disk' => 93.0]);
        $this->assertSame('bad', $v['level']);
        $this->assertStringContainsString('disk', $v['reasons'][0]);
    }

    public function test_high_use_cron_failures_and_alerts(): void
    {
        $this->assertSame('warn', $this->verdict(['memory' => 87.0])['level']);
        $this->assertSame('warn', $this->verdict(['cron_problems' => 2])['level']);
        $this->assertSame('bad', $this->verdict(['security_alerts' => 1])['level']);
        $this->assertSame('warn', $this->verdict(['scheduler' => 'unknown'])['level']);
    }

    public function test_missing_numbers_do_not_break_the_verdict(): void
    {
        $this->assertSame('ok', $this->verdict(['disk' => null, 'memory' => null, 'cpu' => null, 'mysql' => null])['level']);
    }
}
