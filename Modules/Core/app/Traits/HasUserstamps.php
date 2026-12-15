<?php

namespace Modules\Core\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Records who created / last changed / soft-deleted a row. Only acts when someone is signed in,
 * so cron, sync and CLI writes leave the columns NULL. Mass updates through the query builder
 * (DB::table / CompanyDB::table) are not covered.
 */
trait HasUserstamps
{
    public static function bootHasUserstamps(): void
    {
        static::creating(function (Model $m) {
            if ($id = Auth::id()) {
                $m->created_by ??= $id;
                $m->updated_by ??= $id;
            }
        });

        static::updating(function (Model $m) {
            if (($id = Auth::id()) && $m->isDirty() && ! $m->isDirty('updated_by')) {
                $m->updated_by = $id;
            }
        });

        static::deleting(function (Model $m) {
            if (($id = Auth::id()) && ! (method_exists($m, 'isForceDeleting') && $m->isForceDeleting())) {
                $m->deleted_by = $id;
                $m->saveQuietly();
            }
        });

        static::restoring(function (Model $m) {
            $m->deleted_by = null;
        });
    }
}
