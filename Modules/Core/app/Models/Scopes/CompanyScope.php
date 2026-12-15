<?php

namespace Modules\Core\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Modules\Company\Services\CurrentCompany;

/** Filters a model to the company the user (or cron run) is working in. */
class CompanyScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $current = app(CurrentCompany::class);

        if ($current->hasContext()) {
            $builder->where($model->getTable().'.company_id', $current->id());
        }
    }
}
