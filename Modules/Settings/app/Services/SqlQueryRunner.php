<?php

namespace Modules\Settings\Services;

use App\Support\ColumnCrypt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Runs a query that SqlQueryGuard accepted: wrapped (`SELECT * FROM (<query>) q LIMIT 501`, so anything but one SELECT is a
 * syntax error), read-only transaction, 5 second limit, 500 rows. Values that look like ciphertext or password hashes are hidden.
 */
final class SqlQueryRunner
{
    public const MAX_ROWS = 500;

    public const MAX_MS = 5000;

    public const HIDDEN = '🔒 hidden';

    /**
     * @return array{columns:list<string>,rows:list<array<string,mixed>>,more:bool,ms:int,deletable:bool,table:?string,pk:?string,why:?string}
     *
     * @throws SchemaChangeException
     */
    public static function run(string $sql): array
    {
        $db = DB::connection();
        $g = SqlQueryGuard::check($sql, $db->getDatabaseName());
        $wrapped = 'SELECT /*+ MAX_EXECUTION_TIME('.self::MAX_MS.') */ * FROM ('.$g['sql'].') AS q LIMIT '.(self::MAX_ROWS + 1);
        $pdo = $db->getPdo();
        $started = microtime(true);
        $readOnly = $db->transactionLevel() === 0;
        try {
            if ($readOnly) {
                $pdo->exec('START TRANSACTION READ ONLY');
            }
            $st = $pdo->prepare($wrapped);
            $st->execute();
            $names = [];
            for ($i = 0; $i < $st->columnCount(); $i++) {
                $names[] = (string) ($st->getColumnMeta($i)['name'] ?? 'col'.$i);
            }
            $raw = $st->fetchAll(\PDO::FETCH_NUM);
        } catch (\PDOException|QueryException $e) {
            throw new SchemaChangeException('sql', self::cleanError($e));
        } finally {
            if ($readOnly) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (\Throwable) {
                }
            }
        }

        $more = count($raw) > self::MAX_ROWS;
        $rows = [];
        foreach (array_slice($raw, 0, self::MAX_ROWS) as $r) {
            $row = [];
            foreach ($names as $i => $n) {
                $row[$n] = self::show($r[$i]);
            }
            $rows[] = $row;
        }

        $table = $pk = null;
        $why = $g['why'];
        if ($g['table']) {
            [$table, $pk, $why] = self::deletable($g['table'], $names);
        }

        return ['columns' => $names, 'rows' => $rows, 'more' => $more, 'ms' => (int) round((microtime(true) - $started) * 1000),
            'deletable' => $table !== null && $pk !== null, 'table' => $table, 'pk' => $pk, 'why' => $why];
    }

    /** Page sizes offered by the result pagination (SQL query and Search tabs). */
    public const PAGE_SIZES = [10, 20, 50, 100, 500];

    public const DEFAULT_PAGE_SIZE = 10;

    public static function pageSize(mixed $n): int
    {
        $n = (int) $n;

        return in_array($n, self::PAGE_SIZES, true) ? $n : self::DEFAULT_PAGE_SIZE;
    }

    /**
     * One page of a query's result: the total (COUNT over the same query) plus LIMIT / OFFSET. Same guard, read-only transaction
     * and time limit as run(), which stays for the plain "first 500 rows" use.
     *
     * @return array{columns:list<string>,rows:list<array<string,mixed>>,total:int,page:int,pages:int,per_page:int,ms:int,deletable:bool,table:?string,pk:?string,why:?string}
     *
     * @throws SchemaChangeException
     */
    public static function page(string $sql, int $page = 1, int $perPage = self::DEFAULT_PAGE_SIZE): array
    {
        $db = DB::connection();
        $g = SqlQueryGuard::check($sql, $db->getDatabaseName());
        $perPage = self::pageSize($perPage);
        $hint = '/*+ MAX_EXECUTION_TIME('.self::MAX_MS.') */ ';
        $pdo = $db->getPdo();
        $started = microtime(true);
        $readOnly = $db->transactionLevel() === 0;
        try {
            if ($readOnly) {
                $pdo->exec('START TRANSACTION READ ONLY');
            }
            $count = $pdo->prepare('SELECT '.$hint.'COUNT(*) FROM ('.$g['sql'].') AS q');
            $count->execute();
            $total = (int) $count->fetchColumn();
            $pages = max(1, (int) ceil($total / $perPage));
            $page = max(1, min($page, $pages));
            $st = $pdo->prepare('SELECT '.$hint.'* FROM ('.$g['sql'].') AS q LIMIT '.$perPage.' OFFSET '.(($page - 1) * $perPage));
            $st->execute();
            $names = [];
            for ($i = 0; $i < $st->columnCount(); $i++) {
                $names[] = (string) ($st->getColumnMeta($i)['name'] ?? 'col'.$i);
            }
            $raw = $st->fetchAll(\PDO::FETCH_NUM);
        } catch (\PDOException|QueryException $e) {
            throw new SchemaChangeException('sql', self::cleanError($e));
        } finally {
            if ($readOnly) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (\Throwable) {
                }
            }
        }

        $rows = [];
        foreach ($raw as $r) {
            $row = [];
            foreach ($names as $i => $n) {
                $row[$n] = self::show($r[$i]);
            }
            $rows[] = $row;
        }
        $table = $pk = null;
        $why = $g['why'];
        if ($g['table']) {
            [$table, $pk, $why] = self::deletable($g['table'], $names);
        }

        return ['columns' => $names, 'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage,
            'ms' => (int) round((microtime(true) - $started) * 1000), 'deletable' => $table !== null && $pk !== null, 'table' => $table, 'pk' => $pk, 'why' => $why];
    }

    /**
     * Streams the FULL result of a query (not only the 500 shown) as CSV or INSERT statements through $write(string).
     * Same guard as run(); chunked so memory stays small; hidden (ciphertext / hash) values and secret-looking columns are left empty.
     *
     * @param  callable(string):void  $write
     * @return array{rows:int,table:string,stopped:bool}
     *
     * @throws SchemaChangeException
     */
    public static function export(string $sql, string $kind, callable $write): array
    {
        if (! in_array($kind, ['csv', 'sql'], true)) {
            throw new SchemaChangeException('kind', 'Choose CSV or SQL.');
        }
        $db = DB::connection();
        $g = SqlQueryGuard::check($sql, $db->getDatabaseName());
        $pdo = $db->getPdo();
        $max = TableExporter::maxRows();
        $chunk = 1000;
        $table = $g['table'] ?: 'query_result';
        $readOnly = $db->transactionLevel() === 0;
        $count = 0;
        $stopped = false;
        $names = null;
        $secret = [];
        $q = fn (string $c) => '`'.str_replace('`', '', $c).'`';

        try {
            if ($readOnly) {
                $pdo->exec('START TRANSACTION READ ONLY');
            }
            while (true) {
                $take = min($chunk, $max - $count);
                if ($take <= 0) {
                    $stopped = true;
                    break;
                }
                try {
                    $st = $pdo->prepare('SELECT /*+ MAX_EXECUTION_TIME(15000) */ * FROM ('.$g['sql'].") AS q LIMIT $take OFFSET $count");
                    $st->execute();
                    if ($names === null) {
                        $names = [];
                        for ($i = 0; $i < $st->columnCount(); $i++) {
                            $names[] = (string) ($st->getColumnMeta($i)['name'] ?? 'col'.$i);
                        }
                        $secret = array_values(array_filter($names, fn ($c) => CrudSchemaMapper::isSecretColumn($c)));
                        $write($kind === 'csv'
                            ? "\xEF\xBB\xBF".TableExporter::csvLine($names)
                            : '-- Result of a SELECT ('.config('app.env').', '.$db->getDatabaseName().', '.now()->toDateTimeString().")\n-- ".str_replace(["\r", "\n"], ' ', mb_substr($g['sql'], 0, 500))."\n"
                                .($secret ? '-- Left empty (NULL) because they look like secrets: '.implode(', ', $secret)."\n" : '')
                                .($g['table'] ? '' : "-- The query reads more than one table, so the rows are written for a table named query_result.\n")."\n");
                    }
                    $raw = $st->fetchAll(\PDO::FETCH_NUM);
                } catch (\PDOException|QueryException $e) {
                    throw new SchemaChangeException('sql', self::cleanError($e));
                }
                if (! $raw) {
                    break;
                }
                $lines = [];
                foreach ($raw as $r) {
                    $vals = [];
                    foreach ($names as $i => $n) {
                        $v = $r[$i];
                        if (in_array($n, $secret, true) || (is_string($v) && self::show($v) === self::HIDDEN)) {
                            $v = null;
                        }
                        $vals[] = $kind === 'csv' ? TableExporter::csvValue($v) : TableExporter::sqlValue($pdo, $v);
                    }
                    $lines[] = $kind === 'csv' ? TableExporter::csvLine($vals, true) : '('.implode(', ', $vals).')';
                }
                $write($kind === 'csv' ? implode('', $lines) : 'INSERT INTO '.$q($table).' ('.implode(', ', array_map($q, $names)).") VALUES\n".implode(",\n", $lines).";\n");
                $count += count($raw);
                if (count($raw) < $take) {
                    break;
                }
            }
        } finally {
            if ($readOnly) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (\Throwable) {
                }
            }
        }
        if ($stopped && $kind === 'sql') {
            $write("-- Stopped after $max rows (export limit).\n");
        }

        return ['rows' => $count, 'table' => $table, 'stopped' => $stopped];
    }

    /**
     * The single primary-key column of a table that may be deleted from, or the reason it cannot.
     *
     * @return array{0:?string,1:?string,2:?string} [table, pk, why]
     */
    public static function deletableTable(string $table): array
    {
        $table = strtolower($table);
        if (SqlQueryGuard::isProtected($table)) {
            return [null, null, "Rows of \"$table\" cannot be deleted here (protected table)."];
        }
        if (! in_array($table, SchemaInspector::baseTables(), true)) {
            return [null, null, "\"$table\" is not a table of this database."];
        }
        try {
            $schema = SchemaInspector::table($table, true);
        } catch (SchemaChangeException) {
            return [null, null, 'The table could not be read.'];
        }
        $pk = ($schema['indexes']['PRIMARY']['columns'] ?? []);
        if (count($pk) !== 1) {
            return [null, null, 'This table has no single-column primary key, so single rows cannot be picked safely.'];
        }

        return [$table, (string) $pk[0], null];
    }

    /** @return array{0:?string,1:?string,2:?string} */
    private static function deletable(string $table, array $resultColumns): array
    {
        [$t, $pk, $why] = self::deletableTable($table);
        if ($t === null) {
            return [null, null, $why];
        }
        if (! in_array($pk, $resultColumns, true)) {
            return [null, null, "Add the primary key column \"$pk\" to the SELECT (or use SELECT *) to pick rows."];
        }

        return [$t, $pk, null];
    }

    /** Ciphertext and password hashes are never shown; binary garbage cannot be sent as JSON. */
    public static function show(mixed $v): mixed
    {
        if (! is_string($v)) {
            return $v;
        }
        if (str_starts_with($v, ColumnCrypt::PREFIX) || str_starts_with($v, 'eyJpdiI6') || preg_match('/^\$2[aby]\$\d{2}\$/', $v) || str_starts_with($v, '$argon2')) {
            return self::HIDDEN;
        }
        if (! mb_check_encoding($v, 'UTF-8')) {
            return '[binary '.strlen($v).' bytes]';
        }

        return mb_strlen($v) > 2000 ? mb_substr($v, 0, 2000).'… ('.mb_strlen($v).' characters)' : $v;
    }

    private static function cleanError(\Throwable $e): string
    {
        $msg = $e instanceof QueryException && isset($e->errorInfo[2]) ? (string) $e->errorInfo[2] : $e->getMessage();
        $msg = (string) preg_replace('/^SQLSTATE\[[^\]]*\]:\s*[^:]*:\s*(\d+\s*)?/', '', $msg);
        if (stripos($msg, 'Duplicate column name') !== false) {
            return 'Two columns have the same name: give one of them an alias (SELECT a.id AS a_id, b.id AS b_id ...).';
        }
        if (stripos($msg, 'maximum statement execution time') !== false) {
            return 'The query took longer than '.(self::MAX_MS / 1000).' seconds and was stopped. Add a WHERE or a smaller LIMIT.';
        }

        return mb_substr(trim($msg), 0, 400);
    }
}
