<?php

/**
 * Full scan of every GET page: how it answers an Inertia (SPA) request, how long it takes and how many queries it runs.
 *   php tests/tools/route-scan.php [slowMs=300]
 * Read-only (GET only, state-changing / file / cron / api routes are skipped). Uses the real database of .env, signs in as the
 * first super admin. Output: slowest first, with flags.
 */

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$slow = (int) ($argv[1] ?? 300);
$user = User::query()->where('role', 'super_admin')->first() ?? User::query()->first();
if (! $user) {
    fwrite(STDERR, "No user in the database.\n");
    exit(1);
}

$skip = '#^(api/|v1/|_|storage|sanctum|broadcasting|up$|logout|login|cron|core|returnrefund|.*(export|download|stream|backup|raw)\b)#i';
$rows = [];
foreach (Route::getRoutes()->getRoutes() as $r) {
    if (! in_array('GET', $r->methods(), true) || preg_match($skip, $r->uri()) || str_contains($r->uri(), '{')) {
        continue;
    }
    $uri = '/'.ltrim($r->uri(), '/');
    Auth::guard('web')->setUser($user);
    $req = Request::create($uri, 'GET', [], [], [], ['HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'text/html, application/xhtml+xml']);
    $req->setUserResolver(fn () => $user);
    $req->headers->set('X-Inertia-Version', (string) ($version ??= app(HandleInertiaRequests::class)->version($req)));
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t = microtime(true);
    try {
        $res = $kernel->handle($req);
        $ms = (microtime(true) - $t) * 1000;
        $q = count(DB::getQueryLog());
        $type = $res->headers->get('X-Inertia') ? 'inertia' : ($res->isRedirect() ? 'redirect → '.$res->headers->get('Location') : (str_contains((string) $res->headers->get('Content-Type'), 'json') ? 'json' : 'html(FULL RELOAD)'));
        $rows[] = [$uri, $res->getStatusCode(), $type, round($ms), $q];
    } catch (Throwable $e) {
        $rows[] = [$uri, 500, 'error: '.substr($e->getMessage(), 0, 60), round((microtime(true) - $t) * 1000), count(DB::getQueryLog())];
    }
}
usort($rows, fn ($a, $b) => $b[3] <=> $a[3]);
printf("%-42s %-4s %-44s %7s %5s\n", 'URL', 'HTTP', 'RESPONSE', 'ms', 'SQL');
foreach ($rows as [$u, $s, $t, $ms, $q]) {
    $flag = ($ms > $slow ? ' SLOW' : '').($q > 40 ? ' MANY-QUERIES' : '').(str_starts_with($t, 'html') ? ' NOT-SPA' : '');
    printf("%-42s %-4s %-44s %7d %5d%s\n", $u, $s, $t, $ms, $q, $flag);
}
