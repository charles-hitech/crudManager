<?php

namespace Tests\Unit;

use App\Support\CronJobs;
use PHPUnit\Framework\TestCase;

/** Why a listed cron job is not running (voice agent / reports): its own switch, or a reason it is on hold. */
class CronOffReasonTest extends TestCase
{
    public function test_a_job_whose_own_switch_is_off_says_so(): void
    {
        $this->assertSame('Job switch is off', CronJobs::offReason(['key' => 'laravel_log_clear'], false));
        $this->assertSame('Job switch is off', CronJobs::offReason(['key' => 'db_backup'], false, 'paused'));
    }

    public function test_enabled_jobs_are_active_whatever_the_type(): void
    {
        $this->assertNull(CronJobs::offReason(['key' => 'laravel_log_clear'], true));
        $this->assertNull(CronJobs::offReason(['key' => 'db_backup'], true));
    }
}
