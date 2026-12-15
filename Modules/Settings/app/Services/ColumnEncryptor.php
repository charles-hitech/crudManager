<?php

namespace Modules\Settings\Services;

use App\Support\ColumnCrypt;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Modules\Company\Models\Company;
use Modules\Core\Tenancy\TenantManager;

/**
 * Converts the rows that already exist when a column is switched to / from encrypted (Settings > Data Protection,
 * `php artisan data:encrypt`). Works per database: the shared one, plus every company that has its own database.
 *
 * Safe to repeat and to resume: only rows that are not yet in the wanted state are touched (`enc:v1:` prefix), in chunks
 * of 500 by primary key, one transaction per chunk.
 */
class ColumnEncryptor
{
    public const CHUNK = 500;

    /** @return list<array{label:string,run:\Closure}> every database that can hold these tables; run(fn(Connection)) executes there */
    public static function targets(): array
    {
        $out = [['label' => 'shared database', 'run' => fn (\Closure $fn) => $fn(DB::connection())]];
        foreach (Company::whereNotNull('db_created_at')->where('tenancy_enabled', true)->orderBy('id')->get() as $company) {
            if (! $company->db_ready || ! $company->db_name) {
                continue;
            }
            $out[] = ['label' => "#{$company->id} {$company->name} ({$company->db_name})", 'run' => fn (\Closure $fn) => TenantManager::run($company, fn () => $fn(TenantManager::connection()))];
        }

        return $out;
    }

    /**
     * Counts of one column on one connection.
     *
     * @return array{total:int,encrypted:int,plain:int,empty:int}|null null when the table / column is not there
     */
    public static function stats(Connection $db, string $table, string $column): ?array
    {
        $schema = $db->getSchemaBuilder();
        if (! $schema->hasTable($table) || ! $schema->hasColumn($table, $column)) {
            return null;
        }
        $t = '`'.$table.'`';
        $c = '`'.$column.'`';
        $r = $db->selectOne("SELECT COUNT(*) total, COALESCE(SUM($c IS NULL OR $c = ''), 0) empty_n, COALESCE(SUM($c LIKE ?), 0) enc FROM $t", [ColumnCrypt::PREFIX.'%']);
        $total = (int) $r->total;
        $empty = (int) $r->empty_n;
        $enc = (int) $r->enc;

        return ['total' => $total, 'encrypted' => $enc, 'plain' => max(0, $total - $empty - $enc), 'empty' => $empty];
    }

    /**
     * Encrypt (or, with $decrypt, un-encrypt) every row of one column on one connection.
     *
     * @return array{changed:int,failed:int,last_id:?int}
     */
    public static function convert(Connection $db, string $table, string $column, bool $decrypt = false, bool $dryRun = false): array
    {
        if (! $dryRun && ! $decrypt) {
            ColumnCrypt::prepareColumn($db, $table, $column);
        }
        $schema = $db->getSchemaBuilder();
        if (! $schema->hasTable($table) || ! $schema->hasColumn($table, $column) || ! $schema->hasColumn($table, 'id')) {
            return ['changed' => 0, 'failed' => 0, 'last_id' => null];
        }
        $hashCols = array_values(array_filter(ColumnCrypt::hashColumns($table, $column), fn ($h) => $schema->hasColumn($table, $h)));
        $changed = 0;
        $failed = 0;
        $last = 0;
        do {
            $q = $db->table($table)->where('id', '>', $last)->whereNotNull($column)->where($column, '<>', '');
            $decrypt ? $q->where($column, 'like', ColumnCrypt::PREFIX.'%') : $q->where($column, 'not like', ColumnCrypt::PREFIX.'%');
            $rows = $q->orderBy('id')->limit(self::CHUNK)->get(['id', $column]);
            if ($rows->isEmpty()) {
                break;
            }
            if (! $dryRun) {
                $db->transaction(function () use ($db, $table, $column, $rows, $decrypt, $hashCols, &$changed, &$failed) {
                    foreach ($rows as $row) {
                        $stored = (string) $row->{$column};
                        if ($decrypt) {
                            $plain = (string) ColumnCrypt::decrypt($stored);
                            if ($plain === '') {
                                $failed++; // cannot be read (wrong APP_KEY): left as it is, never overwritten with ''

                                continue;
                            }
                            $set = [$column => $plain] + array_fill_keys($hashCols, null);
                        } else {
                            $set = [$column => ColumnCrypt::encrypt($stored)];
                            foreach (ColumnCrypt::hashes($table, $column, $stored) as $h => $v) {
                                if (in_array($h, $hashCols, true)) {
                                    $set[$h] = $v;
                                }
                            }
                            // Verify before the plain text is gone: it must read back exactly.
                            if (ColumnCrypt::decrypt($set[$column]) !== $stored) {
                                $failed++;

                                continue;
                            }
                        }
                        $db->table($table)->where('id', $row->id)->update($set);
                        $changed++;
                    }
                });
            } else {
                $changed += $rows->count();
            }
            $last = (int) $rows->last()->id;
        } while ($rows->count() === self::CHUNK);

        return ['changed' => $changed, 'failed' => $failed, 'last_id' => $last ?: null];
    }

    /** Backfill hash columns for rows already encrypted (e.g. after the hash columns were added later). Not needed normally. */
    public static function rehash(Connection $db, string $table, string $column): int
    {
        ColumnCrypt::prepareColumn($db, $table, $column);
        $n = 0;
        $last = 0;
        do {
            $rows = $db->table($table)->where('id', '>', $last)->where($column, 'like', ColumnCrypt::PREFIX.'%')->orderBy('id')->limit(self::CHUNK)->get(['id', $column]);
            foreach ($rows as $row) {
                $db->table($table)->where('id', $row->id)->update(ColumnCrypt::hashes($table, $column, (string) ColumnCrypt::decrypt($row->{$column})));
                $n++;
            }
            $last = $rows->isEmpty() ? $last : (int) $rows->last()->id;
        } while ($rows->count() === self::CHUNK);

        return $n;
    }

    /**
     * Across every database: counts per target for the given table.column list.
     *
     * @param  array<string,list<string>>  $registry
     * @return list<array{table:string,column:string,total:int,encrypted:int,plain:int,empty:int}> summed over all databases
     */
    public static function overview(array $columns): array
    {
        $sum = [];
        foreach (self::targets() as $target) {
            $target['run'](function (Connection $db) use ($columns, &$sum) {
                foreach ($columns as [$table, $column]) {
                    $s = self::stats($db, $table, $column);
                    $k = $table.'.'.$column;
                    $sum[$k] ??= ['table' => $table, 'column' => $column, 'total' => 0, 'encrypted' => 0, 'plain' => 0, 'empty' => 0];
                    foreach ((array) $s as $f => $v) {
                        $sum[$k][$f] += $v;
                    }
                }
            });
        }

        return array_values($sum);
    }
}
