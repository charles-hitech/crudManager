<?php

namespace Tests\Unit;

use Modules\Settings\Services\ProcessKiller as K;
use PHPUnit\Framework\TestCase;

class ProcessKillerTest extends TestCase
{
    private function row(array $over = []): array
    {
        return $over + ['id' => 500, 'user' => 'app_user', 'host' => '10.0.0.1', 'db' => 'crud_manager', 'command' => 'Sleep', 'time' => 3, 'state' => null, 'query' => null, 'active' => false];
    }

    public function test_only_the_app_users_threads_may_be_killed(): void
    {
        $this->assertNull(K::check($this->row(), 'app_user', 1));
        $this->assertStringContainsString('already gone', (string) K::check(null, 'app_user', 1));
        $this->assertStringContainsString('MySQL user', (string) K::check($this->row(['user' => 'other_site']), 'app_user', 1));
        $this->assertStringContainsString('MySQL user', (string) K::check($this->row(), '', 1)); // unknown app user: refuse
    }

    public function test_the_connection_serving_the_request_is_never_killed(): void
    {
        $this->assertStringContainsString('serving this page', (string) K::check($this->row(['id' => 42]), 'app_user', 42));
    }

    public function test_active_thread_gets_kill_query_and_sleeping_thread_kill_connection(): void
    {
        $this->assertSame(K::QUERY, K::modeFor($this->row(['active' => true, 'command' => 'Query'])));
        $this->assertSame(K::CONNECTION, K::modeFor($this->row()));
    }

    public function test_running_schema_changes_are_recognised(): void
    {
        foreach (['ALTER TABLE a ADD b int', '  alter table a', '/* x */ CREATE INDEX i ON t(c)', 'drop table t', 'TRUNCATE t', 'rename table a to b'] as $sql) {
            $this->assertTrue(K::isDdl($sql), $sql);
        }
        foreach (['SELECT * FROM alter_log', 'insert into t values (1)', null, ''] as $sql) {
            $this->assertFalse(K::isDdl($sql), (string) $sql);
        }
    }
}
