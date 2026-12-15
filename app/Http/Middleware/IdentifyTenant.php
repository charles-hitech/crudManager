<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Tenancy\TenantManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Web requests: point the tenant connection at the company the user is working in.
 * No-op until that company's database is ready (see TenantManager).
 */
class IdentifyTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        TenantManager::connectById(app(CurrentCompany::class)->id());

        return $next($request);
    }
}
