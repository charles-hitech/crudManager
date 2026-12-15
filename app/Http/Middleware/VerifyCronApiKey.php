<?php

namespace App\Http\Middleware;

use App\Support\CronJobs;
use Closure;
use Illuminate\Http\Request;
use Modules\Company\Services\CurrentCompany;
use Symfony\Component\HttpFoundation\Response;

class VerifyCronApiKey
{
    /**
     * Key comes from Settings -> Cron Jobs (if set there), else CRON_ACCESS_KEY in .env.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $apiKey = trim((string) ($request->access_key ?? $request->header('X-ACCESS-Key')));
        $apiKey = str_replace(' ', '+', $apiKey);
        // Each company has its own key; the matching key decides which company this call runs for.
        // Optional company id (X-COMPANY-ID header or company_id param). When sent, the key must belong to that
        // company; when omitted the key alone decides, as before.
        $wanted = trim((string) ($request->header('X-COMPANY-ID') ?? $request->query('company_id') ?? ''));
        $wantedId = ctype_digit($wanted) && $wanted !== '' ? (int) $wanted : null;
        if ($wanted !== '' && $wantedId === null) {
            return response()->json(['status' => 'error', 'message' => 'Invalid company id'], 400);
        }

        $companyId = CronJobs::companyForKey($apiKey, $wantedId);

        if (! $companyId && $wantedId !== null && CronJobs::companyForKey($apiKey)) {
            return response()->json([
                'status' => 'error',
                'message' => "Access key does not belong to company {$wantedId}",
            ], 403);
        }

        if (! $companyId) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized',
            ], 401);
        }

        // Company (or everything) is down for maintenance: no cron/sync work, and nothing is written.
        $current = app(CurrentCompany::class);
        if ($current->isDown($companyId)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Service unavailable: '.$current->downMessage($companyId),
            ], 503);
        }

        return $current->runAs($companyId, function () use ($request, $next) {
            $start = microtime(true);
            $response = $next($request);
            // Remember when this job's URL was last hit (shown as "Last run" in Settings -> Cron Jobs).
            CronJobs::markUrlHit($request, $response->getStatusCode() < 400, microtime(true) - $start);

            return $response;
        });
    }
}
