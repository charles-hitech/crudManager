<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Modules\Settings\Services\SystemMonitor;
use Tests\TestCase;

/** The Linux readers (CPU, memory, project processes) against a fake /proc folder, so they are checked without a Linux box. */
class SystemMonitorLinuxTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->dir = sys_get_temp_dir().'/proc_'.uniqid();
        mkdir($this->dir.'/self', 0777, true);
        file_put_contents($this->dir.'/self/stat', '1 (php) S 0');
        file_put_contents($this->dir.'/cpuinfo', "processor : 0\nprocessor : 1\n");
        SystemMonitor::$procRoot = $this->dir;
    }

    protected function tearDown(): void
    {
        SystemMonitor::$procRoot = '/proc';
        $this->rmdir($this->dir);
        parent::tearDown();
    }

    private function rmdir(string $d): void
    {
        foreach (glob($d.'/*') ?: [] as $p) {
            is_dir($p) ? $this->rmdir($p) : unlink($p);
        }
        @rmdir($d);
    }

    private function readerOf(string $method): mixed
    {
        return (new \ReflectionMethod(SystemMonitor::class, $method))->invoke(null);
    }

    public function test_cpu_percent_comes_from_two_samples(): void
    {
        file_put_contents($this->dir.'/stat', "cpu  100 0 100 800 0 0 0 0 0 0\n");
        $this->readerOf('cpu'); // first reading stores the sample
        file_put_contents($this->dir.'/stat', "cpu  150 0 150 900 0 0 0 0 0 0\n");

        $cpu = $this->readerOf('cpu');

        // total grew by 200, idle by 100 => 50% busy
        $this->assertSame(50.0, (float) $cpu['percent']);
        $this->assertSame(2, $cpu['cores']);
    }

    public function test_memory_uses_available_not_free(): void
    {
        file_put_contents($this->dir.'/meminfo', "MemTotal: 8000000 kB\nMemFree: 500000 kB\nMemAvailable: 2000000 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n");

        $mem = $this->readerOf('memory');

        $this->assertSame(8000000 * 1024, $mem['total']);
        $this->assertSame(75.0, (float) $mem['percent']);
    }

    public function test_unreadable_proc_reports_unavailable_instead_of_failing(): void
    {
        SystemMonitor::$procRoot = $this->dir.'/missing';
        $this->app['env'] = 'production'; // the Windows PowerShell fallback is dev-only, so a Windows test box must not use it

        $this->assertNull($this->readerOf('cpu'));
        $this->assertNull($this->readerOf('memory'));
        $this->assertNull($this->readerOf('ownProcesses'));
    }

    private function proc(int $pid, string $name, int $ticks, int $rssPages): void
    {
        mkdir($this->dir.'/'.$pid);
        file_put_contents($this->dir.'/'.$pid.'/stat', "{$pid} ({$name}) S 1 {$pid} {$pid} 0 -1 4194560 100 0 0 0 {$ticks} 0 0 0 20 0 1 0 100 1000000 500");
        file_put_contents($this->dir.'/'.$pid.'/statm', "1000 {$rssPages} 100 10 0 100 0");
    }

    public function test_own_processes_are_grouped_by_name_with_memory_and_cpu(): void
    {
        $this->proc(100, 'php-fpm', 10, 250);
        $this->proc(101, 'php-fpm', 20, 250);
        $this->proc(102, 'php', 5, 100);

        $first = $this->readerOf('ownProcesses');
        $this->assertNull($first['total_cpu']); // CPU needs a second sample

        usleep(700000);
        file_put_contents($this->dir.'/100/stat', '100 (php-fpm) S 1 100 100 0 -1 4194560 100 0 0 0 70 0 0 0 20 0 1 0 100 1000000 500');
        $second = $this->readerOf('ownProcesses');

        $this->assertSame(3, $second['total_count']);
        $this->assertSame((250 + 250 + 100) * 4096, $second['total_rss']);
        $fpm = collect($second['processes'])->firstWhere('name', 'php-fpm');
        $this->assertSame(2, $fpm['count']);
        $this->assertGreaterThan(0, $fpm['cpu']); // pid 100 used 60 more ticks
    }
}
