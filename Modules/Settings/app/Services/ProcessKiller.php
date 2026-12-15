<?php

namespace Modules\Settings\Services;

use Illuminate\Support\Facades\DB;

/**
 * Kill one MySQL thread from System Monitor > Database. The browser only sends a PID: this class re-reads the
 * thread from the process list and decides whether it may be killed (only threads of the app's own MySQL user,
 * never the connection serving this request). Active thread -> KILL QUERY (the connection stays),
 * sleeping thread -> KILL CONNECTION.
 */
class ProcessKiller
{
    public const QUERY = 'query';

    public const CONNECTION = 'connection';

    /** The MySQL user this app connects as: the only one whose threads may be killed. */
    public static function appUser(): string
    {
        return (string) DB::connection()->getConfig('username');
    }

    /** @return array{id:int,user:string,host:string,db:?string,command:string,time:int,state:?string,query:?string,active:bool}|null */
    public static function find(int $id): ?array
    {
        try {
            $r = DB::selectOne('SELECT /*+ MAX_EXECUTION_TIME(5000) */ ID, USER, HOST, DB, COMMAND, TIME, STATE, INFO, CONNECTION_ID() AS ME FROM information_schema.PROCESSLIST WHERE ID = ?', [$id]);
        } catch (\Throwable) {
            return null;
        }
        if (! $r) {
            return null;
        }

        return [
            'id' => (int) $r->ID, 'user' => (string) $r->USER, 'host' => explode(':', (string) $r->HOST)[0], 'db' => $r->DB,
            'command' => (string) $r->COMMAND, 'time' => (int) $r->TIME, 'state' => $r->STATE,
            'query' => $r->INFO !== null ? mb_substr((string) $r->INFO, 0, 2000) : null,
            'active' => $r->COMMAND !== 'Sleep', 'me' => (int) $r->ME,
        ];
    }

    /** null = this thread may be killed; otherwise the reason it may not. */
    public static function check(?array $row, string $appUser, ?int $myId = null): ?string
    {
        if ($row === null) {
            return 'That process is already gone (it finished or was closed).';
        }
        if ($myId !== null && (int) $row['id'] === $myId) {
            return 'This is the connection serving this page and cannot be killed.';
        }
        if ($appUser === '' || $row['user'] !== $appUser) {
            return 'Only connections of this application\'s MySQL user can be killed here.';
        }

        return null;
    }

    public static function modeFor(array $row): string
    {
        return ! empty($row['active']) ? self::QUERY : self::CONNECTION;
    }

    /** A running schema change: killing it makes MySQL roll it back, so the migration stays pending. */
    public static function isDdl(?string $sql): bool
    {
        return $sql !== null && (bool) preg_match('/^\s*(\/\*.*?\*\/\s*)*(alter|create|drop|truncate|rename|optimize|analyze|repair)\b/is', $sql);
    }

    /** @throws \Throwable the MySQL error (for example when the host does not allow KILL) */
    public static function kill(int $id, string $mode): void
    {
        $id = (int) $id; // an integer only: it is the one value put into the statement
        DB::statement(($mode === self::QUERY ? 'KILL QUERY ' : 'KILL CONNECTION ').$id);
    }
}
