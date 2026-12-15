<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * "Database errors" notification: raised from the exception reporter for trouble that means the database is struggling
 * (not for ordinary application mistakes such as a missing column). One push per error type every 30 minutes.
 * It needs the database for the recipient list and the bell, so it cannot be sent while the database is completely down.
 * Never throws and never recurses (a failure inside it is ignored).
 */
final class DatabaseAlerts
{
    public const THROTTLE_SECONDS = 1800;

    /** MySQL / MariaDB error numbers: [number => short label]. */
    private const CODES = [
        1040 => 'Too many connections',
        1205 => 'Lock wait timeout',
        1213 => 'Deadlock',
        1203 => 'User connection limit reached',
        1021 => 'Disk full',
        1114 => 'Table is full',
        2002 => 'Connection refused',
        2006 => 'MySQL server has gone away',
        2013 => 'Lost connection during query',
        1317 => 'Query interrupted',
    ];

    private static bool $busy = false;

    public static function label(QueryException $e): ?string
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        if (isset(self::CODES[$code])) {
            return self::CODES[$code];
        }
        $m = $e->getMessage();
        foreach (['server has gone away' => 'MySQL server has gone away', 'Lost connection' => 'Lost connection during query', 'Too many connections' => 'Too many connections', 'Lock wait timeout' => 'Lock wait timeout', 'Deadlock found' => 'Deadlock'] as $needle => $label) {
            if (stripos($m, $needle) !== false) {
                return $label;
            }
        }

        return null;
    }

    public static function report(QueryException $e): void
    {
        if (self::$busy) {
            return;
        }
        self::$busy = true;
        try {
            $label = self::label($e);
            if ($label === null || ! Cache::add('push.dberror.'.md5($label), 1, self::THROTTLE_SECONDS)) {
                return;
            }
            // Only the driver's own message: the exception text also carries the SQL with its values, which must not reach a notification.
            $driver = trim((string) ($e->errorInfo[2] ?? ''));
            PushNotifier::notify('db_error', null, 'Database problem: '.$label, mb_substr($driver !== '' ? $driver : $label, 0, 220), '/settings/system-monitor/database');
        } catch (\Throwable) {
        } finally {
            self::$busy = false;
        }
    }
}
