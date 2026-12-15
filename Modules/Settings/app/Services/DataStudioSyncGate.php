<?php

namespace Modules\Settings\Services;

/**
 * Data Studio used to offer "Erply pull" and "Shopify push" on a few tables. Both integrations were removed, so no
 * screen can sync any more: list, add, edit and delete are unaffected. Kept as a small gate so CrudRuntime and
 * CrudBuilderController need no structural change.
 */
class DataStudioSyncGate
{
    /**
     * @param  array<string,array>  $columns  SchemaInspector::table()['columns']
     * @return array{pull:array{supported:bool,available:bool,reason:?string,entity:?string},push:array{supported:bool,available:bool,reason:?string,entity:?string}}
     */
    public static function for(string $table, array $columns): array
    {
        $off = ['supported' => false, 'available' => false, 'reason' => 'The ERPLY and Shopify integrations were removed.', 'entity' => null];

        return ['pull' => $off, 'push' => $off];
    }

    /** Always aborts: no sync capability exists any more. */
    public static function assert(string $table, array $columns, string $cap): void
    {
        abort(410, 'The ERPLY and Shopify integrations were removed.');
    }

    /** Kept for callers that flush the per-request memo (nothing is remembered any more). */
    public static function flush(): void
    {
    }
}
