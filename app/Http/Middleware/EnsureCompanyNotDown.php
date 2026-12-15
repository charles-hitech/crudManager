<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Company\Services\CurrentCompany;
use Symfony\Component\HttpFoundation\Response;

/**
 * While the user's company is down (its own switch, or the system-wide "down all"), show the
 * "under maintenance" page instead of the app. Super admins pass through (the layout shows them a
 * banner) so they can bring the company back up. Guests and cron-key routes have no user, so they pass.
 */
class EnsureCompanyNotDown
{
    /** Still reachable while down: sign out, and moving to another (working) company. */
    private const EXEMPT_PATHS = ['login', 'logout', 'company/switch'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // Only a system super admin may work inside a down company (to bring it back up); everyone else sees the page.
        if (! $user || $user->canManageMaintenance()) {
            return $next($request);
        }

        $current = app(CurrentCompany::class);
        if (! $current->isDown()) {
            return $next($request);
        }

        if (in_array(trim($request->path(), '/'), self::EXEMPT_PATHS, true)) {
            return $next($request);
        }

        $info = $current->downInfo();
        $message = $info['message'] ?? CurrentCompany::DEFAULT_DOWN_MESSAGE;

        // Plain fetch()/axios JSON calls (the sync pages) get a JSON 503 instead of a page.
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['success' => false, 'status' => 'maintenance', 'error' => $message, 'until' => $info['until']?->toIso8601String()], 503);
        }

        // since/until are ISO strings so the browser shows them in the visitor's own timezone; until = null means manual up.
        $response = Inertia::render('Maintenance', [
            'message' => $message,
            'since' => $info['since']?->toIso8601String(),
            'until' => $info['until']?->toIso8601String(),
        ])->toResponse($request);
        // Inertia XHR visits must get a 2xx or the client shows the body in an error modal; full page loads get a real 503.
        $response->setStatusCode($request->header('X-Inertia') ? 200 : 503);

        return $response;
    }
}
