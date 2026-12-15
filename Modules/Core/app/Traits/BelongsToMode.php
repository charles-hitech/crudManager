<?php

namespace Modules\Core\Traits;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\Scopes\ModeScope;
use Modules\Core\Services\ModeManager;

/**
 * Replicates the legacy app's "demo/live" mode scoping: every query against
 * a mode-scoped table is automatically filtered to the active mode, and new
 * rows are auto-tagged with it, exactly like the hand-rolled Database class
 * did for the 16 legacy tables that carry a `mode` column.
 */
trait BelongsToMode
{
    public static function bootBelongsToMode(): void
    {
        static::addGlobalScope(new ModeScope);

        static::creating(function ($model) {
            if (empty($model->mode)) {
                $model->mode = app(ModeManager::class)->getActiveMode();
            }
        });
    }

    /**
     * Query a specific mode regardless of the currently active one
     * (e.g. an admin report spanning both demo and live).
     */
    public function scopeForMode(Builder $query, string $mode): Builder
    {
        return $query->withoutGlobalScope(ModeScope::class)->where($this->getTable().'.mode', $mode);
    }

    /**
     * Query across all modes, ignoring the mode scope entirely.
     */
    public function scopeAnyMode(Builder $query): Builder
    {
        return $query->withoutGlobalScope(ModeScope::class);
    }
}
