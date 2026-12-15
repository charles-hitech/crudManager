<?php

return [
    'name' => 'Core',

    'log' => [
        // debug|info|warning|error — mirrors legacy config/app.php's log.level (debug locally, info in production)
        'level' => env('APP_DEBUG', false) ? 'debug' : 'info',
        'db_logging' => true,
        'channel' => 'stack',
    ],
];
