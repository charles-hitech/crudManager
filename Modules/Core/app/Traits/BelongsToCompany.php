<?php

namespace Modules\Core\Traits;

use Illuminate\Database\Eloquent\Builder;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Models\Scopes\CompanyScope;

/**
 * Company scoping: every query is filtered to the current company and new rows
 * are tagged with it. Works alongside BelongsToMode.
 */
trait BelongsToCompany
{
    // Company data lives in the company's own database once it is active (otherwise the default connection).
    use UsesTenantConnection;

    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope(new CompanyScope);

        static::creating(function ($model) {
            if (empty($model->company_id)) {
                $current = app(CurrentCompany::class);
                $model->company_id = $current->hasContext() ? $current->id() : null;
            }
        });
    }

    public function scopeForCompany(Builder $query, int $companyId): Builder
    {
        return $query->withoutGlobalScope(CompanyScope::class)->where($this->getTable().'.company_id', $companyId);
    }

    public function scopeAnyCompany(Builder $query): Builder
    {
        return $query->withoutGlobalScope(CompanyScope::class);
    }
}
