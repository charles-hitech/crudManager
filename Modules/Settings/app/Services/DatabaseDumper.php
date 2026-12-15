<?php

namespace Modules\Settings\Services;

use Illuminate\Database\Connection;

/**
 * Whole-database dump as plain SQL, in pure PHP (no mysqldump / exec needed: shared hosting often blocks both).
 * Streams table by table in chunks, so memory stays flat. It is a RESTORE-SAFE backup: nothing is masked, nothing is skipped
 * except what the caller names ($skipData keeps the structure but leaves the rows out, e.g. sessions and cache).
 * Restore with the mysql client or phpMyAdmin Import; encrypted values only read again with the same APP_KEY.
 */
final class DatabaseDumper
{
    private const CHUNK = 500;

    /** Cut an INSERT before it grows past this many bytes (max_allowed_packet friendly). */
    private const MAX_STATEMENT = 1_000_000;

    /** Rows of these tables are left out by default (structure stays): they are rebuilt by the app itself. */
    public const DEFAULT_SKIP_DATA = ['sessions', 'cache', 'cache_locks'];

    /**
     * @param  callable(string):void  $write
     * @param  array{skip_data?:list<string>}  $opts
     * @return array{tables:int,rows:int,views:int,bytes:int,database:string}
     */
    public static function dump(Connection $conn, callable $write, array $opts = []): array
    {
        $db = $conn->getDatabaseName();
        $skip = array_map('strtolower', $opts['skip_data'] ?? self::DEFAULT_SKIP_DATA);
        $pdo = $conn->getPdo();
        $bytes = 0;
        $out = function (string $s) use ($write, &$bytes) {
            $bytes += strlen($s);
            $write($s);
        };

        $objects = $conn->table('information_schema.TABLES')->where('TABLE_SCHEMA', $db)->orderBy('TABLE_NAME')->get(['TABLE_NAME', 'TABLE_TYPE']);
        $tables = $views = [];
        foreach ($objects as $o) {
            if ($o->TABLE_TYPE === 'VIEW') {
                $views[] = (string) $o->TABLE_NAME;
            } else {
                $tables[] = (string) $o->TABLE_NAME;
            }
        }

        $out("-- Database backup of `$db`\n-- Created ".now()->toDateTimeString().' ('.config('app.env').")\n"
            ."-- Contains every table with its rows, including password hashes and encrypted values: keep this file private.\n"
            ."-- Restore: mysql -u USER -p DATABASE < file.sql  (or phpMyAdmin > Import). Encrypted values need the same APP_KEY.\n\n"
            ."SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET time_zone='+00:00';\n\n");

        $snapshot = false;
        try {
            $conn->statement('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $snapshot = true;
        } catch (\Throwable) {
            // MyISAM-only server: the dump still works, just without one consistent point in time.
        }

        $rows = 0;
        try {
            foreach ($tables as $t) {
                $rows += self::table($conn, $pdo, $t, ! in_array(strtolower($t), $skip, true), $out);
            }
            foreach ($views as $v) {
                $create = (array) $conn->selectOne('SHOW CREATE VIEW `'.str_replace('`', '', $v).'`');
                $sql = (string) ($create['Create View'] ?? '');
                if ($sql !== '') {
                    $sql = preg_replace('/\sDEFINER\s*=\s*\S+(\s+SQL SECURITY)/i', '$1', $sql) ?? $sql;
                    $out("-- View `$v`\nDROP VIEW IF EXISTS `$v`;\n$sql;\n\n");
                }
            }
        } finally {
            if ($snapshot) {
                try {
                    $conn->statement('COMMIT');
                } catch (\Throwable) {
                }
            }
        }

        $out("SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- End of backup\n");

        return ['tables' => count($tables), 'rows' => $rows, 'views' => count($views), 'bytes' => $bytes, 'database' => $db];
    }

    /** @param  callable(string):void  $out */
    private static function table(Connection $conn, \PDO $pdo, string $table, bool $withData, callable $out): int
    {
        $q = fn (string $c) => '`'.str_replace('`', '', $c).'`';
        $create = (array) $conn->selectOne('SHOW CREATE TABLE '.$q($table));
        $sql = (string) ($create['Create Table'] ?? '');
        if (! $withData) {
            // Structure only: no DROP and IF NOT EXISTS, so restoring into a live database never empties a table whose rows were left out.
            $sql = preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $sql) ?? $sql;
            $out('-- Table '.$q($table)." (structure only, rows left out)\n".($sql !== '' ? $sql.";\n" : "-- The structure could not be read.\n")."\n");

            return 0;
        }
        $out('-- Table '.$q($table)."\nDROP TABLE IF EXISTS ".$q($table).";\n".($sql !== '' ? $sql.";\n" : "-- The structure could not be read.\n"));

        $cols = $conn->table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $conn->getDatabaseName())->where('TABLE_NAME', $table)
            ->where(fn ($w) => $w->whereNull('GENERATION_EXPRESSION')->orWhere('GENERATION_EXPRESSION', ''))
            ->orderBy('ORDINAL_POSITION')->pluck('COLUMN_NAME')->map(fn ($c) => (string) $c)->all();
        if (! $cols) {
            $out("\n");

            return 0;
        }
        $pkCols = $conn->table('information_schema.KEY_COLUMN_USAGE')->where('TABLE_SCHEMA', $conn->getDatabaseName())->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', 'PRIMARY')->orderBy('ORDINAL_POSITION')->pluck('COLUMN_NAME')->map(fn ($c) => (string) $c)->all();
        $pk = count($pkCols) === 1 ? $pkCols[0] : null;
        $order = $pkCols ?: [$cols[0]];

        $head = 'INSERT INTO '.$q($table).' ('.implode(', ', array_map($q, $cols)).') VALUES';
        $count = 0;
        $last = null;
        $offset = 0;
        while (true) {
            $query = $conn->table($table)->select($cols)->limit(self::CHUNK);
            foreach ($order as $o) {
                $query->orderBy($o);
            }
            if ($pk) {
                if ($last !== null) {
                    $query->where($pk, '>', $last);
                }
            } else {
                $query->offset($offset);
            }
            $rows = $query->get();
            if ($rows->isEmpty()) {
                break;
            }

            $buf = [];
            $size = 0;
            foreach ($rows as $r) {
                $r = (array) $r;
                if ($pk) {
                    $last = $r[$pk];
                }
                $vals = [];
                foreach ($cols as $c) {
                    $vals[] = TableExporter::sqlValue($pdo, $r[$c]);
                }
                $line = '('.implode(', ', $vals).')';
                if ($buf && $size + strlen($line) > self::MAX_STATEMENT) {
                    $out($head."\n".implode(",\n", $buf).";\n");
                    $buf = [];
                    $size = 0;
                }
                $buf[] = $line;
                $size += strlen($line);
            }
            if ($buf) {
                $out($head."\n".implode(",\n", $buf).";\n");
            }
            $count += $rows->count();
            $offset += $rows->count();
            if ($rows->count() < self::CHUNK) {
                break;
            }
        }
        $out("\n");

        return $count;
    }
}
