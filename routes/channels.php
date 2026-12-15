<?php

use Illuminate\Support\Facades\Broadcast;
use Modules\Company\Services\CurrentCompany;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

// Everything a company sees live (dashboard counts, cron status). Only users allowed in that company may listen.
Broadcast::channel('company.{companyId}', function ($user, $companyId) {
    return app(CurrentCompany::class)->canUse((int) $companyId, $user);
});

// System Monitor (CPU, memory, database, scheduler heartbeat): system super admins only.
Broadcast::channel('system-monitor', function ($user) {
    return (bool) $user->isSuperAdmin();
});
