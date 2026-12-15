<?php

namespace Modules\SyncCore\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Replicates the cumulative sync_state seed across migrations 001, 004,
 * 006, 012, 017, 018, 020, 021: one cursor row per (entity_type,
 * direction), duplicated across both modes. A missing row here causes
 * the corresponding sync to fall back to an expensive full-catalog
 * fetch, so this list must stay complete as new entity types are added.
 */
class SyncCoreDatabaseSeeder extends Seeder
{
    private const ENTITY_DIRECTIONS = [
        ['invoice', 'erply_pull'],
        ['order', 'erply_pull'],
        ['payment', 'erply_pull'],
        ['payment_deletion', 'erply_pull'],
        ['credit_note', 'erply_pull'],
        ['refund', 'erply_pull'],
        ['purchase_order', 'erply_pull'],
        ['purchase_invoice', 'erply_pull'],
        ['customer', 'erply_pull'],
        ['supplier', 'erply_pull'],
        ['product', 'erply_pull'],
        ['inventory_registration', 'erply_pull'],
        ['inventory_writeoff', 'erply_pull'],
    ];

    public function run(): void
    {
        foreach (['demo', 'live'] as $mode) {
            foreach (self::ENTITY_DIRECTIONS as [$entityType, $direction]) {
                DB::table('sync_state')->updateOrInsert(
                    ['entity_type' => $entityType, 'direction' => $direction, 'mode' => $mode],
                    ['records_synced' => 0, 'updated_at' => now()]
                );
            }
        }
    }
}
