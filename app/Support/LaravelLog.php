<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Modules\Settings\Models\AppSetting;

/** Reads (tail only) and clears the Laravel log files in storage/logs. */
class LaravelLog
{
    private const TAIL_BYTES = 524288; // 512 KB

    public static function path(): string
    {
        return storage_path('logs/laravel.log');
    }

    /** @return string[] laravel.log plus daily files (laravel-YYYY-MM-DD.log) */
    public static function files(): array
    {
        clearstatcache();

        return array_values(array_filter(array_merge([self::path()], glob(storage_path('logs/laravel-*.log')) ?: []), 'is_file'));
    }

    /** Newest log file (the daily channel writes laravel-DATE.log). */
    public static function current(): string
    {
        $files = self::files();
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        return $files[0] ?? self::path();
    }

    public static function size(): int
    {
        return array_sum(array_map('filesize', self::files()));
    }

    public static function modified(): ?string
    {
        $f = self::current();

        return is_file($f) ? date('d M Y, H:i:s', filemtime($f)) : null;
    }

    /** @return array<int, array{at:string,env:string,level:string,message:string,trace:string}> newest first */
    public static function entries(int $limit = 200, ?string $level = null, ?string $search = null, ?string $from = null, ?string $to = null): array
    {
        clearstatcache();
        $file = self::current();
        if (! is_file($file) || filesize($file) === 0) {
            return [];
        }

        $size = filesize($file);
        $fh = fopen($file, 'rb');
        $start = max(0, $size - self::TAIL_BYTES);
        fseek($fh, $start);
        $text = (string) stream_get_contents($fh);
        fclose($fh);

        // Drop the (probably partial) first entry when we started mid-file.
        if ($start > 0 && ($pos = strpos($text, "\n[")) !== false) {
            $text = substr($text, $pos + 1);
        }

        $parts = preg_split('/^(?=\[\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})/m', $text, -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        foreach (array_reverse($parts) as $p) {
            if (! preg_match('/^\[([^\]]+)\]\s+([\w.\-]+)\.(\w+):\s?(.*)/s', $p, $m)) {
                continue;
            }
            $lines = explode("\n", rtrim($m[4]), 2);
            $e = [
                'id' => self::entryId($p), 'at' => $m[1], 'env' => $m[2], 'level' => strtoupper($m[3]),
                'message' => mb_substr($lines[0], 0, 2000), 'trace' => mb_substr($lines[1] ?? '', 0, 20000),
            ];
            if ($level && $e['level'] !== strtoupper($level)) {
                continue;
            }
            $day = substr($e['at'], 0, 10); // Y-m-d
            if (($from && $day < $from) || ($to && $day > $to)) {
                continue;
            }
            if ($search && stripos($e['message'].' '.$e['trace'], $search) === false) {
                continue;
            }
            $out[] = $e;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** Stable id of one raw log entry (hash of its text). */
    public static function entryId(string $raw): string
    {
        return substr(sha1(rtrim($raw)), 0, 16);
    }

    /**
     * Remove the entries with these ids from the current log file (streamed, file locked while rewriting).
     * Returns how many entries were removed.
     */
    public static function deleteEntries(array $ids): int
    {
        $ids = array_flip(array_filter($ids, 'is_string'));
        $file = self::current();
        if (! $ids || ! is_file($file)) {
            return 0;
        }

        $fh = fopen($file, 'c+b');
        if (! $fh || ! flock($fh, LOCK_EX)) {
            return 0;
        }

        $tmp = tmpfile();
        $removed = 0;
        $block = '';
        $flush = function () use (&$block, &$removed, $ids, $tmp) {
            if ($block === '') {
                return;
            }
            if (isset($ids[self::entryId($block)])) {
                $removed++;
            } else {
                fwrite($tmp, $block);
            }
            $block = '';
        };

        rewind($fh);
        while (($line = fgets($fh)) !== false) {
            if (preg_match('/^\[\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $line)) {
                $flush();
            }
            $block .= $line;
        }
        $flush();

        if ($removed > 0) {
            rewind($tmp);
            ftruncate($fh, 0);
            rewind($fh);
            stream_copy_to_stream($tmp, $fh);
            fflush($fh);
        }
        flock($fh, LOCK_UN);
        fclose($fh);
        fclose($tmp);

        return $removed;
    }

    /** Empty every Laravel log file; returns the bytes freed. */
    public static function clear(string $via = 'manual'): int
    {
        $freed = 0;
        foreach (self::files() as $f) {
            $freed += (int) filesize($f);
            file_put_contents($f, '', LOCK_EX);
        }

        try {
            AppSetting::setMany(['laravel_log_last_cleared' => json_encode([
                'at' => now()->toIso8601String(), 'via' => $via, 'freed' => $freed,
            ])]);
        } catch (\Throwable) {
        }

        return $freed;
    }

    /** When the log was last cleared (manually or by the scheduler), or null. */
    public static function lastCleared(): ?array
    {
        $d = json_decode((string) AppSetting::get('laravel_log_last_cleared', ''), true);
        if (! is_array($d) || empty($d['at'])) {
            return null;
        }
        $at = Carbon::parse($d['at'])->setTimezone(config('app.timezone'));

        return ['at' => $at->format('d M Y, H:i:s'), 'ago' => $at->diffForHumans(), 'via' => $d['via'] ?? 'manual', 'freed' => (int) ($d['freed'] ?? 0)];
    }
}
