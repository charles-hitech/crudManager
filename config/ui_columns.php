<?php

/*
|--------------------------------------------------------------------------
| Schema change from the UI (System Monitor > Database)
|--------------------------------------------------------------------------
|
| The generator only touches the tables listed here. Every table in config('tenancy.tables') is allowed
| automatically; add central-database tables (users, roles, ...) below only when you really need them.
| Dropping or renaming columns and narrowing a type are never offered in the UI: those stay a developer
| migration (pull request + review).
|
*/
return [
    'extra_tables' => [],

    /** Above this many rows the preview warns that the ALTER may lock the table: run it off-peak. */
    'big_table_rows' => 100000,

    /**
     * true: "Create migration file" writes into database/migrations (local, where git lives).
     * false: no file is written; the page offers "Open in GitHub" links instead (a server has no .git).
     * Default: on only for APP_ENV local / testing. Any other value (production, staging, ...) is a server.
     */
    'write_files' => (bool) env('SCHEMA_WRITE_FILES', in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),

    /** "Open in GitHub": repository (owner/name) and the branches a file may be committed to. */
    'github' => [
        'repo' => env('SCHEMA_GITHUB_REPO', 'HiTechValley/erplyToShopifyIntegration'),
        'branches' => ['staging', 'live'],
    ],
];
