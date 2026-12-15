<?php

namespace Modules\MenuManagement\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fixed order of the sidebar parent menus (sections).
 *
 * The sidebar lists sections in the order of their first item's sort_order, so the order of the parent menus
 * is set by numbering every item: sections in SECTIONS order first, then any extra section an admin created,
 * and inside a section the items keep their current relative order. Numbers go 10, 20, 30 ... and always stay
 * within 0-999, which is the most Menu Manager accepts when it saves.
 *
 * Safe to run any number of times (migration and seeder both call it).
 */
class MenuOrder
{
    /** Parent menus, top to bottom. Menu Management sits inside Admin. */
    public const SECTIONS = ['Dashboard', 'Analytics', 'Logs', 'Setting', 'Data', 'Admin'];

    public static function normalize(): void
    {
        if (! Schema::hasTable('menu_items')) {
            return;
        }

        $query = DB::table('menu_items')->orderBy('sort_order')->orderBy('menu_key');
        if (Schema::hasColumn('menu_items', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        $items = $query->get(['menu_key', 'section', 'sort_order']);
        if ($items->isEmpty()) {
            return;
        }

        // Rank of each section: known ones by SECTIONS, extra ones after them in order of first appearance.
        $rank = array_flip(self::SECTIONS);
        foreach ($items as $item) {
            $rank[$item->section] ??= count($rank);
        }

        $ordered = $items->values()->map(fn ($item, $i) => [$rank[$item->section], $i, $item])
            ->sortBy(fn ($row) => [$row[0], $row[1]])->pluck(2)->values();

        $step = max(1, min(10, intdiv(999, $ordered->count())));
        foreach ($ordered as $n => $item) {
            $sort = ($n + 1) * $step;
            if ((int) $item->sort_order !== $sort) {
                DB::table('menu_items')->where('menu_key', $item->menu_key)->update(['sort_order' => $sort]);
            }
        }
    }
}
