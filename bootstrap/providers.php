<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    // Modules (Modules/<Name>), Core first.
    Modules\Core\Providers\CoreServiceProvider::class,
    Modules\Auth\Providers\AuthServiceProvider::class,
    Modules\UserManagement\Providers\UserManagementServiceProvider::class,
    Modules\Dashboard\Providers\DashboardServiceProvider::class,
    Modules\Settings\Providers\SettingsServiceProvider::class,
    Modules\SyncCore\Providers\SyncCoreServiceProvider::class,
    Modules\MenuManagement\Providers\MenuManagementServiceProvider::class,
    Modules\Company\Providers\CompanyServiceProvider::class,
    Modules\ModeManagement\Providers\ModeManagementServiceProvider::class,
];
