<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Visible
    |--------------------------------------------------------------------------
    |
    | The multi-tenancy feature is hidden by default: no Settings toggle, no company database screens,
    | no /companies/database route and no tenant:* commands. The switching layer underneath stays in
    | place and falls through to the normal connection while the `multitenancy_enabled` setting is off.
    | Set TENANCY_VISIBLE=true in .env to bring the feature back.
    |
    */
    'visible' => (bool) env('TENANCY_VISIBLE', false),

    /*
    |--------------------------------------------------------------------------
    | Tenant tables
    |--------------------------------------------------------------------------
    |
    | Tables that live in each company's own database. Everything else (users, roles, companies,
    | menus, modes, app_settings, sessions, cache, jobs) stays in the central database.
    | `php artisan tenant:dump-schema` turns the current definition of these tables into
    | database/schema/tenant-baseline.sql, which `tenant:create` loads into a new company database.
    |
    | company_id is kept on these tables on purpose: company scoping (CompanyScope / CompanyDB) keeps
    | working unchanged, and existing rows can be copied over as they are.
    |
    */
    'tables' => [
        'activity_log', 'api_payloads', 'settings', 'sync_log', 'sync_state',
    ],

    /** Baseline schema file loaded into a new company database. */
    'baseline' => database_path('schema/tenant-baseline.sql'),

    /** Migrations that change tenant tables after the baseline (run per company by `tenant:migrate`). */
    'migrations_path' => 'database/migrations/tenant',

    /** Separator between statements in the baseline file. */
    'statement_separator' => "\n-- ;;\n",
];
