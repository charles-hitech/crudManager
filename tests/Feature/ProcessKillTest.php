<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Settings\Services\ProcessKiller;
use PDO;
use Tests\TestCase;

/** Kills a real second connection on the test database; the current connection is never touched. */
class ProcessKillTest extends TestCase
{
    private function secondConnection(): PDO
    {
        $c = config('database.connections.'.config('database.default'));
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'] ?? 3306, $c['database']);

        return new PDO($dsn, $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    public function test_a_sleeping_connection_of_the_app_user_can_be_closed(): void
    {
        $other = $this->secondConnection();
        $id = (int) $other->query('SELECT CONNECTION_ID()')->fetchColumn();

        $row = ProcessKiller::find($id);
        $this->assertNotNull($row);
        $this->assertNull(ProcessKiller::check($row, ProcessKiller::appUser(), $row['me']));
        $this->assertSame(ProcessKiller::CONNECTION, ProcessKiller::modeFor($row));

        ProcessKiller::kill($id, ProcessKiller::CONNECTION);
        usleep(300000);

        $this->assertNull(ProcessKiller::find($id), 'the thread should be gone');
    }

    public function test_the_current_connection_and_unknown_ids_are_refused(): void
    {
        $me = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $row = ProcessKiller::find($me);
        $this->assertNotNull($row);
        $this->assertNotNull(ProcessKiller::check($row, ProcessKiller::appUser(), $row['me']));

        $this->assertNull(ProcessKiller::find(4294967290));
        $this->assertStringContainsString('already gone', (string) ProcessKiller::check(null, ProcessKiller::appUser(), $me));
    }
}
