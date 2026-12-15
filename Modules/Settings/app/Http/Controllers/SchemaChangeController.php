<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireMasterPin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Settings\Services\GithubNewFileLink;
use Modules\Settings\Services\SchemaChangeException;
use Modules\Settings\Services\SchemaAudit;
use Modules\Settings\Services\SchemaChangeGenerator;
use Modules\Settings\Services\SchemaInspector;
use Modules\Settings\Services\UiMigrator;

/**
 * "Schema change" card on System Monitor > Database. It never runs SQL: it writes a migration file
 * (add column, add index, drop index, widen type) that then shows up as pending and is run by MigrateController.
 * System super admin only, only while the migrate switch is on, never in production (generate locally, commit, push).
 */
class SchemaChangeController extends Controller
{
    public function tables(Request $request): JsonResponse
    {
        $this->authorizeSchema($request);

        return response()->json([
            'tables' => SchemaInspector::existingTables(),
            'table_rows' => SchemaInspector::tableRows(),
            'can_write' => $this->writesFiles(),
            'types' => SchemaChangeGenerator::catalog(),
        ])->header('Cache-Control', 'no-store');
    }

    public function table(Request $request): JsonResponse
    {
        $this->authorizeSchema($request);

        try {
            $s = SchemaInspector::table((string) $request->query('table'));
        } catch (SchemaChangeException $e) {
            return $this->fail($e);
        }

        return response()->json(['table' => $request->query('table')] + $s)->header('Cache-Control', 'no-store');
    }

    /** What the file would contain and the approximate SQL. No password, nothing is written. */
    public function preview(Request $request): JsonResponse
    {
        $this->authorizeSchema($request);

        try {
            $built = $this->build($request);
        } catch (SchemaChangeException $e) {
            return $this->fail($e);
        }

        return response()->json([
            'summary' => $built['summary'], 'sql' => $built['sql'], 'warnings' => $built['warnings'],
            'php' => $built['php'], 'destructive' => $built['destructive'],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeSchema($request);
        if (! $this->writesFiles()) {
            SchemaAudit::record($request, SchemaAudit::SCHEMA, 'file_blocked', 'Schema change file refused: this server does not write files ('.(string) $request->input('operation').' on '.(string) $request->input('table').')', $this->inputForAudit($request));
            abort(403, 'This server cannot save files into git. Use "Open in GitHub" (or generate the file on your local machine), commit it, deploy, then run it here.');
        }

        $request->validate(['backup_confirmed' => ['accepted']], ['backup_confirmed.accepted' => 'Confirm that you have taken a database backup.']);

        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }

        try {
            $built = $this->build($request);
        } catch (SchemaChangeException $e) {
            // Rejected on the real create step only (previews would be noise): shows reserved-name / injection attempts.
            SchemaAudit::record($request, SchemaAudit::SCHEMA, 'file_rejected', 'Schema change rejected ('.$e->field.'): '.$e->getMessage(), ['field' => $e->field] + $this->inputForAudit($request), 'info');

            return $this->fail($e);
        }

        $files = SchemaInspector::write($built);

        SchemaAudit::record($request, SchemaAudit::SCHEMA, 'file_created', 'Schema change file created: '.$built['summary'], [
            'operation' => $built['operation'], 'table' => $built['table'], 'files' => $files,
            'sql' => implode(";\n", $built['sql']), 'warnings' => $built['warnings'],
            // What the table looked like before this change (the file is created, the ALTER has not run yet).
            'before' => SchemaInspector::createStatement($built['table']),
        ] + $this->inputForAudit($request));

        return response()->json(['ok' => true, 'summary' => $built['summary'], 'files' => $files, 'pending' => count(UiMigrator::pending())]);
    }

    /**
     * Server mode: writes nothing. Returns GitHub "new file" links with the migration already filled in; the person
     * commits it with their own GitHub login (no token on the server). Needs the master PIN like store().
     */
    public function github(Request $request): JsonResponse
    {
        $this->authorizeSchema($request);
        if ($this->writesFiles()) {
            abort(404); // local machines write the file instead
        }

        $branches = (array) config('ui_columns.github.branches', []);
        $request->validate(['branch' => ['required', 'string', 'in:'.implode(',', $branches)]]);

        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }

        try {
            $built = $this->build($request);
        } catch (SchemaChangeException $e) {
            SchemaAudit::record($request, SchemaAudit::SCHEMA, 'file_rejected', 'Schema change rejected ('.$e->field.'): '.$e->getMessage(), ['field' => $e->field] + $this->inputForAudit($request), 'info');

            return $this->fail($e);
        }

        $repo = (string) config('ui_columns.github.repo');
        $branch = (string) $request->input('branch');
        $paths = SchemaInspector::exportPaths($built);
        try {
            $links = array_map(fn ($p) => GithubNewFileLink::make($repo, $branch, $p, $built['php']), $paths);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        SchemaAudit::record($request, SchemaAudit::SCHEMA, 'file_exported', 'Schema change exported to GitHub links: '.$built['summary'], [
            'operation' => $built['operation'], 'table' => $built['table'], 'repo' => $repo, 'branch' => $branch, 'files' => $paths,
            'sql' => implode(";\n", $built['sql']), 'warnings' => $built['warnings'],
            'before' => SchemaInspector::createStatement($built['table']),
        ] + $this->inputForAudit($request));

        return response()->json([
            'ok' => true, 'summary' => $built['summary'], 'sql' => $built['sql'], 'warnings' => $built['warnings'],
            'filename' => basename($paths[0]), 'content' => $built['php'], 'repo' => $repo, 'branch' => $branch,
            'links' => array_map(fn ($l) => $l + ['label' => $l['path']], $links),
        ]);
    }

    private function writesFiles(): bool
    {
        return (bool) config('ui_columns.write_files');
    }

    /** @throws SchemaChangeException */
    private function build(Request $request): array
    {
        $in = $request->only(['operation', 'table', 'column', 'type', 'length', 'precision', 'scale', 'values', 'unsigned', 'col_index', 'col_unique', 'nullable', 'default', 'comment', 'columns', 'unique', 'index', 'to', 'confirm', 'confirm_name', 'timestamps', 'soft_deletes']);
        if (($in['operation'] ?? '') === 'create_table') {
            // A table that does not exist yet: nothing to inspect, only whether the name is taken.
            $name = (string) ($in['table'] ?? '');
            $in['_big_rows'] = (int) config('ui_columns.big_table_rows', 100000);

            return SchemaChangeGenerator::build($in, ['exists' => preg_match('/^[a-z][a-z0-9_]*$/', $name) && SchemaInspector::tableExists($name), 'columns' => [], 'indexes' => [], 'rows' => 0], (string) $request->user()->username);
        }
        $schema = SchemaInspector::table((string) ($in['table'] ?? ''));

        // UNIQUE index: count repeated values first (read-only, 10 s limit). Only real column names reach the query.
        if (($in['operation'] ?? '') === 'add_index' && filter_var($in['unique'] ?? false, FILTER_VALIDATE_BOOL)) {
            $asked = array_values((array) ($in['columns'] ?? []));
            $known = array_values(array_filter($asked, fn ($c) => is_string($c) && isset($schema['columns'][$c])));
            if ($known && count($known) === count($asked) && count($known) <= 4) {
                $schema['duplicates'] = SchemaInspector::duplicateGroups((string) $in['table'], $known);
            }
        }
        $in['_big_rows'] = (int) config('ui_columns.big_table_rows', 100000);

        return SchemaChangeGenerator::build($in, $schema, (string) $request->user()->username);
    }

    /** What the user submitted (no password, no confirmation flags): enough to see what was tried. */
    private function inputForAudit(Request $request): array
    {
        return ['input' => $request->only(['operation', 'table', 'column', 'type', 'length', 'precision', 'scale', 'values', 'unsigned', 'col_index', 'col_unique', 'nullable', 'default', 'columns', 'unique', 'index', 'to', 'timestamps', 'soft_deletes'])];
    }

    private function fail(SchemaChangeException $e): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => [$e->field => [$e->getMessage()]]], 422);
    }

    /** System super admin, and the migrate switch must be on: otherwise the route does not exist. */
    private function authorizeSchema(Request $request): void
    {
        abort_unless($request->user()?->canManageMaintenance(), 403, 'Only a system super admin can change the schema.');
        abort_unless(UiMigrator::enabled(), 404);
    }
}
