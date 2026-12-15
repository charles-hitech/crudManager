<?php

use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
$app = require_once __DIR__.'/../bootstrap/app.php';

// Vite tags (build/manifest.json) must come from the folder the browser actually downloads assets from.
// On cPanel this index.php lives in public_html while the app lives elsewhere, so the default public path would differ.
$app->usePublicPath(__DIR__);

$app->handleRequest(Request::capture());
