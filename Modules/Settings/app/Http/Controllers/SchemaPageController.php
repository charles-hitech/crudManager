<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Modules\Settings\Services\SchemaAudit;
use Modules\Settings\Services\UiMigrator;

/**
 * "Migrations & schema" page: the migrations switch, Run migrations and the Schema change form, away from the
 * read-only System Monitor tabs because they change the live database structure. System super admin only.
 * The JSON endpoints it calls are MigrateController and SchemaChangeController (unchanged URLs).
 */
class SchemaPageController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->canManageMaintenance(), 403, 'Only a system super admin can open this page.');

        return Inertia::render('Settings::SystemMonitor/Schema', [
            'pageTitle' => 'Migrations & schema',
            'env' => (string) config('app.env'),
            'database' => (string) DB::connection()->getDatabaseName(),
            'canWrite' => (bool) config('ui_columns.write_files'),
            'githubBranches' => array_values((array) config('ui_columns.github.branches', [])),
            'migrateState' => UiMigrator::state() + ['pending' => count(UiMigrator::pending())],
            // Loaded after the page renders: it reads the activity log.
            'history' => Inertia::defer(fn () => SchemaAudit::page(max(1, $request->integer('hp', 1)), $request->integer('hs', 10))),
        ]);
    }
}
