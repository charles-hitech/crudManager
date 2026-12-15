<?php

namespace Modules\Settings\Services;

use App\Support\ColumnCrypt;
use Illuminate\Support\Facades\DB;

/**
 * Table export for the Migrations & schema page: structure (`CREATE TABLE`), data as CSV, or structure + data as an .sql file
 * of INSERTs. Streams in chunks (never the whole table in memory), refuses protected tables' data, never writes secret-looking
 * columns (NULL) and keeps ciphertext out of the CSV.
 */
final class TableExporter
{
    public const KINDS = ['structure', 'csv', 'sql'];

    private const CHUNK = 500;

    public static function maxRows(): int
    {
        return (int) config('ui_columns.export_max_rows', 200000);
    }

    /** @return list<array{name:string,rows:int,protected:bool}> */
    public static function tables(): array
    {
        $rows = SchemaInspector::tableRows(true);
        $cols = SchemaInspector::columnNames();

        return array_map(function ($t) use ($rows, $cols) {
            $protected = SqlQueryGuard::isProtected($t);

            return ['name' => $t, 'rows' => (int) ($rows[$t] ?? 0), 'protected' => $protected, 'columns' => $protected ? [] : ($cols[$t] ?? [])];
        }, SchemaInspector::baseTables());
    }

    /** @throws SchemaChangeException */
    public static function assertExportable(string $table, string $kind): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new SchemaChangeException('kind', 'Choose what to export.');
        }
        if (! in_array(strtolower($table), SchemaInspector::baseTables(), true)) {
            throw new SchemaChangeException('table', 'Choose a table of this database.');
        }
        if ($kind !== 'structure' && SqlQueryGuard::isProtected($table)) {
            throw new SchemaChangeException('table', "The data of \"$table\" is protected (logins, secrets or access rules) and cannot be exported. Its structure can.");
        }
    }

    public static function structure(string $table): string
    {
        $create = SchemaInspector::createStatement($table);

        return "-- Structure of `$table` (".config('app.env').', '.DB::connection()->getDatabaseName().', '.now()->toDateTimeString().")\n"
            .($create !== null ? $create.";\n" : "-- The structure could not be read.\n");
    }

    /**
     * Writes the export piece by piece through $write(string).
     *
     * @param  callable(string):void  $write
     * @return array{rows:int,masked:list<string>,stopped:bool}
     */
    public static function stream(string $table, string $kind, callable $write): array
    {
        $table = strtolower($table);
        if ($kind === 'structure') {
            $write(self::structure($table));

            return ['rows' => 0, 'masked' => [], 'stopped' => false];
        }

        $schema = SchemaInspector::table($table, true);
        $cols = array_keys($schema['columns']);
        $secret = array_values(array_filter($cols, fn ($c) => CrudSchemaMapper::isSecretColumn($c)));
        $pkCols = $schema['indexes']['PRIMARY']['columns'] ?? [];
        $pk = count($pkCols) === 1 ? (string) $pkCols[0] : null;
        $q = fn (string $c) => '`'.str_replace('`', '', $c).'`';
        $pdo = DB::connection()->getPdo();

        if ($kind === 'csv') {
            $write("\xEF\xBB\xBF".self::csvLine($cols));
        } else {
            $write("-- Data export of `$table` (".config('app.env').', '.DB::connection()->getDatabaseName().', '.now()->toDateTimeString().")\n"
                .($secret ? '-- Left empty (NULL) because they look like secrets: '.implode(', ', $secret)."\n" : '')
                ."-- Encrypted values are exported as they are stored: they can only be read again with this server's APP_KEY.\n\n"
                .self::structure($table)."\n");
        }

        $max = self::maxRows();
        $count = 0;
        $last = null;
        $offset = 0;
        $stopped = false;
        $insertHead = 'INSERT INTO '.$q($table).' ('.implode(', ', array_map($q, $cols)).') VALUES';
        while (true) {
            $take = min(self::CHUNK, $max - $count);
            if ($take <= 0) {
                $stopped = true;
                break;
            }
            $query = DB::table($table)->limit($take);
            if ($pk) {
                $query->orderBy($pk);
                if ($last !== null) {
                    $query->where($pk, '>', $last);
                }
            } else {
                $query->orderBy($cols[0])->offset($offset);
            }
            $rows = $query->get();
            if ($rows->isEmpty()) {
                break;
            }
            $lines = [];
            foreach ($rows as $r) {
                $r = (array) $r;
                if ($pk) {
                    $last = $r[$pk];
                }
                $vals = [];
                foreach ($cols as $c) {
                    $v = in_array($c, $secret, true) ? null : $r[$c];
                    $vals[] = $kind === 'csv' ? self::csvValue($v) : self::sqlValue($pdo, $v);
                }
                $lines[] = $kind === 'csv' ? self::csvLine($vals, true) : '('.implode(', ', $vals).')';
            }
            $write($kind === 'csv' ? implode('', $lines) : $insertHead."\n".implode(",\n", $lines).";\n");
            $count += $rows->count();
            $offset += $rows->count();
            if ($rows->count() < $take) {
                break;
            }
        }
        if ($stopped) {
            $write($kind === 'csv' ? '' : "-- Stopped after $max rows (export limit). Export the rest with a WHERE in your own tool.\n");
        }

        return ['rows' => $count, 'masked' => $secret, 'stopped' => $stopped];
    }

    /** CSV cell: ciphertext hidden, spreadsheet formulas defused. */
    public static function csvValue(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        $s = (string) $v;
        if (ColumnCrypt::isCipher($s) || str_starts_with($s, 'eyJpdiI6')) {
            return '[encrypted]';
        }
        if (! mb_check_encoding($s, 'UTF-8')) {
            return '[binary]';
        }

        return $s !== '' && in_array($s[0], ['=', '+', '-', '@'], true) && ! is_numeric($s) ? "'".$s : $s;
    }

    /** @param  list<mixed>  $cells */
    public static function csvLine(array $cells, bool $already = false): string
    {
        $out = [];
        foreach ($cells as $c) {
            $c = $already ? (string) $c : (string) $c;
            $out[] = preg_match('/[",\r\n]/', $c) ? '"'.str_replace('"', '""', $c).'"' : $c;
        }

        return implode(',', $out)."\r\n";
    }

    public static function sqlValue(\PDO $pdo, mixed $v): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        $s = (string) $v;
        if (! mb_check_encoding($s, 'UTF-8')) {
            return '0x'.bin2hex($s);
        }

        return (string) $pdo->quote($s);
    }
}
