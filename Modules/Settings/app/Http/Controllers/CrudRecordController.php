<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Realtime;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Core\Services\ActivityLogger;
use Modules\MenuManagement\Services\MenuAccessService;
use Modules\Settings\Models\CrudWidget;
use Modules\Settings\Services\CrudRuntime;
use Modules\Settings\Services\DataScreenMenu;
use Modules\Settings\Services\SchemaAudit;

/** The screen a saved CRUD widget produces: list, add / edit, delete, bulk status. */
class CrudRecordController extends Controller
{
    /** $write = the action changes data (add, edit, delete, status): needs write access to the screen's menu. */
    private function runtime(Request $request, string $slug, bool $write = false): array
    {
        $w = CrudWidget::where('slug', $slug)->where('is_active', true)->firstOrFail();
        $key = $w->menu_key ?: DataScreenMenu::keyFor($w->slug);
        $access = app(MenuAccessService::class);
        $user = $request->user();
        abort_unless($write ? $access->canWrite($user, $key) : $access->canRead($user, $key), 403, $write ? 'You only have read access to this screen.' : 'You do not have access to this screen.');

        return [$w, new CrudRuntime($w)];
    }

    public function show(Request $request, string $slug)
    {
        [$w, $rt] = $this->runtime($request, $slug);

        return Inertia::render('Settings::DataStudio/Show', [
            'pageTitle' => $w->title,
            'def' => $rt->definition(),
        ]);
    }

    /** The Add (no id) / Edit (id) form as its own page, for screens set to "Separate page". */
    public function formPage(Request $request, string $slug, ?string $id = null)
    {
        [$w, $rt] = $this->runtime($request, $slug, true);
        $def = $rt->definition();
        if ($id === null) {
            abort_unless($def['actions']['create'] ?? false, 403, 'Adding records is switched off for this screen.');
            $row = null;
        } else {
            $row = $rt->formRow($id); // 403 when this record cannot be edited, null when it does not exist
            abort_unless($row !== null, 404);
        }

        return Inertia::render('Settings::DataStudio/Form', [
            'pageTitle' => $id === null ? 'Add record' : 'Edit record',
            'def' => $def,
            'recordId' => $id,
            'row' => $row,
        ]);
    }

    /** Row details as JSON (the details window). */
    public function details(Request $request, string $slug, string $id)
    {
        [, $rt] = $this->runtime($request, $slug);

        return response()->json($rt->details($id))->header('Cache-Control', 'no-store');
    }

    /** Row details as their own page (screens set to "Separate page"). */
    public function viewPage(Request $request, string $slug, string $id)
    {
        [$w, $rt] = $this->runtime($request, $slug);

        return Inertia::render('Settings::DataStudio/Details', [
            'pageTitle' => 'Record details',
            'def' => $rt->definition(),
            'details' => $rt->details($id),
        ]);
    }

    /** Options of a linked-table column's select / filter: ?q= searches the display column, ?id= pins the current value. */
    public function lookup(Request $request, string $slug, string $column)
    {
        [, $rt] = $this->runtime($request, $slug);

        return response()->json(['options' => $rt->lookup($column, (string) $request->query('q', ''), $request->query('id'))])->header('Cache-Control', 'no-store');
    }

    public function list(Request $request, string $slug)
    {
        [, $rt] = $this->runtime($request, $slug);
        // Counts-only refresh (live count block): no rows query at all.
        if ($request->boolean('counts_only')) {
            return response()->json(['status_counts' => $rt->statusCounts(), 'total_all' => $rt->totalAll(), 'custom_counts' => $rt->customCounts()])->header('Cache-Control', 'no-store');
        }
        $data = $rt->paginate($request->query('q'), $request->query('sort'), (string) $request->query('dir', 'desc'), $request->query('status'), $request->integer('page', 1), (array) $request->query('f', []), $request->integer('per_page') ?: null, (string) $request->query('count', ''));

        // Counts only when asked (default yes): paging / sorting does not change them.
        $extra = $request->boolean('counts', true) ? ['status_counts' => $rt->statusCounts(), 'total_all' => $rt->totalAll(), 'custom_counts' => $rt->customCounts()] : [];

        return response()->json($data + $extra)->header('Cache-Control', 'no-store');
    }

    public function form(Request $request, string $slug, string $id)
    {
        [, $rt] = $this->runtime($request, $slug, true);
        $row = $rt->formRow($id);
        abort_unless($row !== null, 404);

        return response()->json(['row' => $row])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $slug)
    {
        [$w, $rt] = $this->runtime($request, $slug, true);
        $r = $rt->create($request->all());
        $this->audit($request, $w, 'record_created', "Record added in {$w->table_name}", ['id' => $r['id']]);

        return response()->json(['ok' => true, 'id' => $r['id']]);
    }

    public function update(Request $request, string $slug, string $id)
    {
        [$w, $rt] = $this->runtime($request, $slug, true);
        $r = $rt->update($id, $request->all());
        $this->audit($request, $w, 'record_updated', "Record {$id} changed in {$w->table_name}", ['id' => $id, 'columns' => implode(',', array_keys($r['data']))]);

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, string $slug, string $id)
    {
        [$w, $rt] = $this->runtime($request, $slug, true);
        $rt->delete($id);
        $this->audit($request, $w, 'record_deleted', "Record {$id} deleted from {$w->table_name}", ['id' => $id]);

        return response()->json(['ok' => true]);
    }

    /** One-click update of a single column from the list (Yes/No flip, or a status value). */
    public function toggle(Request $request, string $slug, string $id)
    {
        [$w, $rt] = $this->runtime($request, $slug, true);
        $data = $request->validate(['column' => ['required', 'string', 'max:120'], 'value' => ['nullable', 'string', 'max:100']]);
        $r = $rt->toggle($id, $data['column'], $data['value'] ?? null);
        $this->audit($request, $w, 'record_toggled', "Record {$id}: {$r['column']} set to \"{$r['value']}\" in {$w->table_name}", ['id' => $id, 'column' => $r['column']]);

        return response()->json(['ok' => true] + $r);
    }

    /** Delete the selected rows (master password required; see the route). */
    public function bulkDelete(Request $request, string $slug)
    {
        [$w, $rt] = $this->runtime($request, $slug, true);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:'.CrudRuntime::MAX_BULK], 'ids.*' => ['required']]);
        $r = $rt->bulkDelete($data['ids']);
        $this->audit($request, $w, 'bulk_delete', "{$r['deleted']} record(s) deleted from {$w->table_name} (selected ".count($data['ids']).')', $r);

        return response()->json($r);
    }

    public function bulkStatus(Request $request, string $slug)
    {
        [$w, $rt] = $this->runtime($request, $slug, true);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:'.CrudRuntime::MAX_BULK], 'ids.*' => ['required'], 'value' => ['required', 'string', 'max:100']]);
        $r = $rt->bulkStatus($data['ids'], $data['value']);
        $this->audit($request, $w, 'bulk_status', "Status set to \"{$data['value']}\" on {$r['changed']} record(s) in {$w->table_name}", $r);

        return response()->json($r);
    }

    private function audit(Request $request, CrudWidget $w, string $event, string $message, array $ctx = []): void
    {
        SchemaAudit::record($request, 'crud', $event, $message, ['widget' => $w->slug] + $ctx, ActivityLogger::INFO);
        Realtime::tables(); // every audited action here is a write: refresh live row counts
    }
}
