<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Start / stop the Reverb server from the Settings screen (super admin).
 *  - start: spawns `php artisan reverb:start` detached (works on Windows and Linux, no supervisor needed).
 *  - stop:  `reverb:restart` signal; a running server shuts itself down gracefully when it sees it.
 * Needs process functions (proc_open) enabled; many shared hosts disable them, then the UI says so.
 * On a host that kills background processes keep a cron watchdog / supervisor as well.
 */
final class ReverbProcess
{
    public static function canSpawn(): bool
    {
        if (! function_exists('proc_open')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return ! in_array('proc_open', $disabled, true);
    }

    /** @return array{ok: bool, message: string} */
    public static function start(): array
    {
        if (ReverbSettings::test()['ok']) {
            return ['ok' => true, 'message' => 'The socket server is already running.'];
        }
        if (config('broadcasting.default') !== 'reverb' || blank(config('broadcasting.connections.reverb.key'))) {
            return ['ok' => false, 'message' => 'Save an app key and secret first.'];
        }
        if (! self::canSpawn()) {
            return ['ok' => false, 'message' => 'This server does not allow starting processes from the web (proc_open is disabled). Start it from SSH: php artisan reverb:start'];
        }
        $php = (new PhpExecutableFinder)->find(false);
        if (! $php) {
            return ['ok' => false, 'message' => 'Cannot find the PHP command line binary.'];
        }

        $o = config('broadcasting.connections.reverb.options', []);
        $host = preg_match('/^[A-Za-z0-9.\-]+$/', (string) ($o['host'] ?? '')) ? $o['host'] : '127.0.0.1';
        $port = (int) ($o['port'] ?? 8080);
        $log = storage_path('logs/reverb.log');
        $artisan = base_path('artisan');
        $args = 'reverb:start --host='.$host.' --port='.$port;

        $cmd = PHP_OS_FAMILY === 'Windows'
            ? 'start /B "" "'.$php.'" "'.$artisan.'" '.$args.' >> "'.$log.'" 2>&1'
            : 'nohup '.escapeshellarg($php).' '.escapeshellarg($artisan).' '.$args.' >> '.escapeshellarg($log).' 2>&1 &';

        $logSize = is_file($log) ? (int) filesize($log) : 0;
        try {
            $p = Process::fromShellCommandline($cmd, base_path(), self::childEnv())->setTimeout(10);
            $p->disableOutput(); // no pipes, so the detached server never keeps this request waiting
            $p->run();
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Could not start the socket server: '.$e->getMessage()];
        }

        // Give it a moment to bind its port.
        for ($i = 0; $i < 6; $i++) {
            usleep(700000);
            if (ReverbSettings::test()['ok']) {
                return ['ok' => true, 'message' => 'Socket server started.'];
            }
        }

        if (str_contains(self::logTail($logSize), 'Failed to listen')) {
            return ['ok' => false, 'message' => 'The socket server could not listen on '.$host.':'.$port.' (the port is in use or blocked). Stop the other program using it or change the port; details are in storage/logs/reverb.log.'];
        }

        $hint = ($o['scheme'] ?? 'http') === 'https' ? ' The Server address scheme is https: the socket server answers plain http on 127.0.0.1, switch it to http.' : '';
        $last = self::lastLogLine(self::logTail($logSize));

        return ['ok' => false, 'message' => 'Started the process but the socket server is not answering at '.($o['scheme'] ?? 'http').'://'.$host.':'.$port.'.'.$hint.($last !== '' ? ' Log: '.$last : ' The log is empty (the process may have been killed by the host or the PHP binary is wrong); see storage/logs/reverb.log.')];
    }

    /**
     * Same thing `php artisan reverb:restart` does. Done by hand because Reverb's artisan commands are only
     * registered in console runs, so Artisan::call() fails inside a web request.
     */
    public static function signalRestart(): void
    {
        Cache::forever('laravel:reverb:restart', Carbon::now()->getTimestamp());
    }

    /**
     * Environment for the detached server: exactly the real process environment, passed explicitly.
     * Without this (Symfony's default = null) a Windows child started from a request cannot open any socket
     * ("Failed to listen ... The operation completed successfully"). Request-only variables
     * (HTTP_*, REQUEST_*, ...) are not handed on.
     *
     * @return array<string, string|false>
     */
    private static function childEnv(): array
    {
        $env = getenv();
        $serverOnly = array_diff(array_keys(array_filter($_SERVER + $_ENV, 'is_scalar')), array_keys($env));

        return $env + array_fill_keys($serverOnly, false);
    }

    /** Last meaningful line of the Reverb log, cut short and free of ANSI colour codes. */
    private static function lastLogLine(string $log): string
    {
        $log = (string) preg_replace('/\[[0-9;]*m/', '', $log);
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $log) ?: []), fn ($l) => $l !== ''));

        return mb_substr((string) (end($lines) ?: ''), 0, 220);
    }

    /** Reverb log text written after byte $from (this start attempt only). */
    private static function logTail(int $from): string
    {
        $f = storage_path('logs/reverb.log');
        if (! is_readable($f) || filesize($f) <= $from) {
            return '';
        }
        $h = fopen($f, 'rb');
        fseek($h, $from);
        $t = (string) stream_get_contents($h);
        fclose($h);

        return $t;
    }

    /** @return array{ok: bool, message: string} */
    public static function stop(): array
    {
        try {
            self::signalRestart();
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Could not signal the socket server: '.$e->getMessage()];
        }
        // A running server notices the signal within a few seconds and exits.
        for ($i = 0; $i < 12; $i++) {
            sleep(1);
            if (! ReverbSettings::test()['ok']) {
                return ['ok' => true, 'message' => 'Socket server stopped.'];
            }
        }

        return ['ok' => false, 'message' => 'The stop signal was sent but the socket server is still answering. It may be run by a supervisor that restarts it.'];
    }

    /** @return array{ok: bool, message: string} */
    public static function restart(): array
    {
        $stop = self::stop();
        if (! $stop['ok'] && ReverbSettings::test()['ok']) {
            return $stop;
        }

        return self::start();
    }
}
