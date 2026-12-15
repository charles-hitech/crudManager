<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\Request;
use Mockery\MockInterface;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Services\SchemaAudit;
use Tests\TestCase;

/** Audit entries for migrations / schema changes. The activity logger is mocked, so nothing touches the database. */
class SchemaAuditTest extends TestCase
{
    private function request(): Request
    {
        $user = new User;
        $user->forceFill(['id' => 77, 'username' => 'root.admin']);

        $request = Request::create('/settings/system-monitor/migrate', 'POST', [], [], [], ['REMOTE_ADDR' => '10.1.2.3']);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_entry_carries_category_user_ip_and_event(): void
    {
        $this->mock(ActivityLogger::class, function (MockInterface $m) {
            $m->shouldReceive('log')->once()->withArgs(function ($level, $message, $category, $context, $userId) {
                return $level === 'warning'
                    && $message === 'Migrations switched ON for 30 minutes'
                    && $category === 'migration'
                    && $userId === '77'
                    && $context['event'] === 'switch_on'
                    && $context['user'] === 'root.admin'
                    && $context['ip'] === '10.1.2.3'
                    && array_key_exists('env', $context) && array_key_exists('database', $context);
            });
        });

        SchemaAudit::record($this->request(), SchemaAudit::MIGRATION, 'switch_on', 'Migrations switched ON for 30 minutes');
    }

    public function test_sql_and_output_are_capped_and_other_text_is_cut(): void
    {
        $this->mock(ActivityLogger::class, function (MockInterface $m) {
            $m->shouldReceive('log')->once()->withArgs(function ($level, $message, $category, $context) {
                return $level === 'error'
                    && mb_strlen($context['sql']) < SchemaAudit::MAX_SQL + 30 && str_ends_with($context['sql'], '(truncated)')
                    && mb_strlen($context['output']) < SchemaAudit::MAX_OUTPUT + 30
                    && mb_strlen($context['note']) < 2030
                    && $context['ok'] === false;
            });
        });

        SchemaAudit::record($this->request(), SchemaAudit::MIGRATION, 'run_finished', 'failed', [
            'ok' => false, 'sql' => str_repeat('x', 20000), 'output' => str_repeat('y', 9000), 'note' => str_repeat('z', 5000),
        ], 'error');
    }

    public function test_a_failing_logger_never_breaks_the_action(): void
    {
        $this->mock(ActivityLogger::class, function (MockInterface $m) {
            $m->shouldReceive('log')->andThrow(new \RuntimeException('db down'));
        });

        SchemaAudit::record($this->request(), SchemaAudit::SCHEMA, 'file_created', 'x');
        $this->assertTrue(true); // reached: no exception escaped
    }

    public function test_request_without_a_user_is_still_recorded(): void
    {
        $this->mock(ActivityLogger::class, function (MockInterface $m) {
            $m->shouldReceive('log')->once()->withArgs(fn ($l, $msg, $cat, $ctx, $userId) => $userId === null && $ctx['user'] === null);
        });

        SchemaAudit::record(Request::create('/x', 'POST'), SchemaAudit::SCHEMA, 'file_blocked', 'x');
    }

    public function test_cut_marks_truncation(): void
    {
        $this->assertSame('abc', SchemaAudit::cut('abc', 10));
        $this->assertSame("ab\n… (truncated)", SchemaAudit::cut('abcdef', 2));
    }
}
