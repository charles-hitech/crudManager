<?php

/*
| Jobs the in-app scheduler can run. Enabled flag + interval are edited in
| Settings -> Cron Jobs (stored in app_settings), so the server only needs:
|   * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
| `url` is the key-protected HTTP endpoint for hosts that can only call URLs.
*/
return [
    'intervals' => [1, 5, 10, 15, 30, 60, 120, 360, 720, 1440],

    // Sub-minute intervals Laravel's scheduler supports (needs the every-minute cron line; see App\Support\CronJobs).
    'seconds' => [5, 10, 15, 20, 30],

    // Dashboard "Last Sync Times" entity_type (sync_state) -> the cron job that keeps it up to date.
    'entities' => [],

    'jobs' => [
        // ---- Maintenance ----
        ['key' => 'laravel_log_clear', 'group' => 'Maintenance', 'label' => 'Clear Laravel log', 'command' => 'log:clear', 'url' => null, 'minutes' => 1440],
        ['key' => 'db_backup', 'group' => 'Maintenance', 'label' => 'Database backup', 'command' => 'db:backup', 'url' => null, 'minutes' => 1440],
        ['key' => 'security_scan', 'group' => 'Maintenance', 'label' => 'Security scan', 'command' => 'security:scan', 'url' => null, 'minutes' => 360],
    ],
];
