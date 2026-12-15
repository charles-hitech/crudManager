<?php

namespace Modules\Settings\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Deletes picked rows (by primary key) of one table. Everything is checked again here: the page is never trusted. */
final class RowDeleter
{
    public const MAX_IDS = 100;

    /**
     * @param  list<int|string>  $ids
     * @return array{deleted:int,table:string,pk:string,snapshot:list<array>}
     *
     * @throws SchemaChangeException
     */
    public static function delete(string $table, array $ids): array
    {
        [$t, $pk, $why] = SqlQueryRunner::deletableTable($table);
        if ($t === null) {
            throw new SchemaChangeException('table', (string) $why);
        }
        $ids = array_values(array_unique(array_filter(array_map(fn ($i) => is_scalar($i) ? (string) $i : '', $ids), fn ($i) => $i !== '' && strlen($i) <= 64)));
        if (! $ids || count($ids) > self::MAX_IDS) {
            throw new SchemaChangeException('ids', 'Pick 1 to '.self::MAX_IDS.' rows.');
        }

        $db = DB::connection();
        try {
            return $db->transaction(function () use ($db, $t, $pk, $ids) {
                $rows = $db->table($t)->whereIn($pk, $ids)->get();
                if ($rows->isEmpty()) {
                    throw new SchemaChangeException('ids', 'Those rows no longer exist.');
                }
                $snapshot = $rows->map(fn ($r) => array_map(fn ($v) => SqlQueryRunner::show($v), (array) $r))->all();
                $deleted = $db->table($t)->whereIn($pk, $rows->pluck($pk)->all())->delete();

                return ['deleted' => (int) $deleted, 'table' => $t, 'pk' => $pk, 'snapshot' => $snapshot];
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new SchemaChangeException('ids', 'These rows are still used by other tables (foreign key), so they cannot be deleted.');
            }
            throw new SchemaChangeException('ids', 'The delete failed: '.mb_substr((string) ($e->errorInfo[2] ?? $e->getMessage()), 0, 300));
        }
    }
}
