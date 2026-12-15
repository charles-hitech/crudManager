<?php

namespace Modules\Core\Traits;

use Modules\Core\Tenancy\TenantManager;

/**
 * For models that always live in the central database (users, roles, companies, menus, modes...),
 * even while a company's tenant connection is active.
 */
trait UsesCentralConnection
{
    public function getConnectionName()
    {
        return TenantManager::centralName() ?? $this->connection;
    }
}
