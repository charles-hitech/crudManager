<?php

namespace Modules\Core\Traits;

use Modules\Core\Tenancy\TenantManager;

/**
 * For models whose rows live in a company's own database. Uses the "tenant" connection once the
 * current company's database is active, otherwise the model's normal (default) connection.
 */
trait UsesTenantConnection
{
    public function getConnectionName()
    {
        return TenantManager::connectionName() ?? $this->connection;
    }
}
