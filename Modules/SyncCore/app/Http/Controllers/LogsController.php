<?php

namespace Modules\SyncCore\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Modules\Core\Models\ActivityLog;

/**
 * Ports templates/logs.php, including extractDocRefs() — a bare
 * function in the legacy template, moved here as a private method
 * per the "move view-embedded logic into proper classes" requirement.
 * activity_log has no mode column in the legacy schema, so (unlike
 * every other page in this app) this view is intentionally NOT
 * mode-scoped — logs span both modes by design.
 */
class LogsController extends Controller
{
    private const PER_PAGE = 20;

    public function index(Request $request)
    {
        $filterLevel = $request->query('level', '');
        $filterCategory = $request->query('category', '');
        $filterSearch = $request->query('search', '');
        // Date range (date_from / date_to). Legacy single `date` is treated as that one day.
        $legacyDate = $request->query('date', '');
        $filterFrom = $request->query('date_from', $legacyDate);
        $filterTo = $request->query('date_to', $legacyDate);
        $page = max(1, (int) $request->query('page', 1));

        // Get per_page parameter, default to PER_PAGE constant, validate allowed values
        $perPage = (int) $request->query('per_page', self::PER_PAGE);
        $allowedPerPage = [20, 50, 100, 200, 500];
        if (! in_array($perPage, $allowedPerPage, true)) {
            $perPage = self::PER_PAGE;
        }

        $query = ActivityLog::query();
        if ($filterLevel) {
            $query->where('level', $filterLevel);
        }
        if ($filterCategory) {
            $query->where('category', $filterCategory);
        }
        if ($filterSearch) {
            $query->where('message', 'like', "%{$filterSearch}%");
        }
        if ($filterFrom) {
            $query->whereDate('created_at', '>=', $filterFrom);
        }
        if ($filterTo) {
            $query->whereDate('created_at', '<=', $filterTo);
        }

        $totalLogs = $query->count();
        $totalPages = max(1, (int) ceil($totalLogs / $perPage));
        $logs = $query->orderByDesc('created_at')->forPage($page, $perPage)->get();

        $logs->each(function ($log) {
            $log->doc_refs = $this->extractDocRefs($log->message);
        });

        $userNames = DB::table('users')->whereIn('id', $logs->pluck('user_id')->filter()->unique())->pluck('name', 'id');

        $categories = ActivityLog::query()->distinct()->orderBy('category')->pluck('category');

        return Inertia::render('SyncCore::Logs', [
            'pageTitle' => 'Activity Logs',
            'logs' => $logs->map(fn ($l) => [
                'id' => $l->id,
                'created_at' => (string) $l->created_at,
                'level' => $l->level,
                'category' => $l->category,
                'message' => $l->message,
                'context' => $l->context,
                'ip_address' => $l->ip_address,
                'user' => $l->user_id ? ($userNames[$l->user_id] ?? 'User #'.$l->user_id) : null,
                'doc_refs' => array_values($l->doc_refs),
            ])->values()->all(),
            'categories' => $categories->values()->all(),
            'totalLogs' => $totalLogs,
            'totalPages' => $totalPages,
            'page' => $page,
            'perPage' => $perPage,
            'filterLevel' => (string) $filterLevel,
            'filterCategory' => (string) $filterCategory,
            'filterSearch' => (string) $filterSearch,
            'filterDateFrom' => (string) $filterFrom,
            'filterDateTo' => (string) $filterTo,
        ]);
    }

    /**
     * Extracts displayable document references from a log message.
     * Returns a de-duplicated array of short label strings.
     */
    private function extractDocRefs(string $msg): array
    {
        $refs = [];

        // ERPLY invoice numbers: ERPLY-101180, ERPLY-101180-R1234567
        if (preg_match_all('/ERPLY-\d+[\w-]*/i', $msg, $m)) {
            foreach ($m[0] as $r) {
                $refs[] = $r;
            }
        }

        // ERPLY# style (purchase orders): ERPLY#12345
        if (preg_match_all('/ERPLY#(\d+)/i', $msg, $m)) {
            foreach ($m[0] as $r) {
                $refs[] = $r;
            }
        }

        // "invoice #12345" or "payment #12345"
        if (preg_match_all('/(?:invoice|payment)\s+#(\d{3,})/i', $msg, $m)) {
            foreach ($m[1] as $r) {
                $refs[] = '#'.$r;
            }
        }

        return array_unique($refs);
    }
}
