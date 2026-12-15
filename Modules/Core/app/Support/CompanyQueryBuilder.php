<?php

namespace Modules\Core\Support;

use Illuminate\Database\Query\Builder;

/** Query builder that stamps company_id on every row written through it. */
class CompanyQueryBuilder extends Builder
{
    public function insert(array $values)
    {
        return parent::insert($values ? CompanyDB::withCompany($values) : $values);
    }

    public function insertGetId(array $values, $sequence = null)
    {
        return parent::insertGetId(CompanyDB::withCompany($values), $sequence);
    }

    public function insertOrIgnore(array $values)
    {
        return parent::insertOrIgnore($values ? CompanyDB::withCompany($values) : $values);
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        return parent::upsert($values ? CompanyDB::withCompany($values) : $values, $uniqueBy, $update);
    }
}
