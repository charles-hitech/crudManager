<?php

/**
 * Queries one Inertia page runs, grouped (spot N+1).   php tests/tools/count-queries.php /settings [/another ...]
 */

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$user = User::query()->first();
foreach (array_slice($argv, 1) ?: ['/settings'] as $uri) {
    $req = Request::create($uri, 'GET', [], [], [], ['HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    $req->headers->set('X-Inertia-Version', (string) app(HandleInertiaRequests::class)->version($req));
    Auth::guard('web')->setUser($user);
    $req->setUserResolver(fn () => $user);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t = microtime(true);
    $res = $kernel->handle($req);
    $ms = round((microtime(true) - $t) * 1000);
    $log = DB::getQueryLog();
    $c = [];
    foreach ($log as $q) {
        $k = substr(preg_replace('/\s+/', ' ', $q['query']), 0, 100);
        $c[$k] = ($c[$k] ?? 0) + 1;
    }
    arsort($c);
    echo "$uri  HTTP {$res->getStatusCode()}  {$ms}ms  ".count($log)." queries\n";
    foreach (array_slice($c, 0, 4, true) as $k => $n) {
        echo "   {$n}x $k\n";
    }
}
