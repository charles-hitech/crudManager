<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireMasterPin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Settings\Services\ProcessKiller;
use Modules\Settings\Services\SchemaAudit;

/**
 * "Kill" button of the Running processes table (System Monitor > Database). System super admin + master PIN.
 * The System Monitor itself stays read-only: this is a separate endpoint and every outcome is audit-logged.
 */
class ProcessKillController extends Controller
{
    public function kill(Request $request): JsonResponse
    {
        abort_unless($request->user()?->canManageMaintenance(), 403, 'Only a system super admin can kill a database process.');

        $data = $request->validate(['pid' => ['required', 'integer', 'min:1', 'max:4294967295']]);
        $pid = (int) $data['pid'];

        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }

        $row = ProcessKiller::find($pid);
        $reason = ProcessKiller::check($row, ProcessKiller::appUser(), $row['me'] ?? null);
        if ($reason !== null) {
            SchemaAudit::record($request, SchemaAudit::DATABASE, 'process_kill_denied', "Kill of process $pid refused: $reason", ['pid' => $pid] + $this->about($row), 'info');

            return response()->json(['success' => false, 'message' => $reason], 422);
        }

        $mode = ProcessKiller::modeFor($row);
        try {
            ProcessKiller::kill($pid, $mode);
        } catch (\Throwable $e) {
            SchemaAudit::record($request, SchemaAudit::DATABASE, 'process_kill_failed', "Kill of process $pid failed: ".$e->getMessage(), ['pid' => $pid, 'mode' => $mode] + $this->about($row), 'error');

            return response()->json(['success' => false, 'message' => 'MySQL refused the kill: '.$e->getMessage()], 422);
        }

        SchemaAudit::record($request, SchemaAudit::DATABASE, 'process_killed', ($mode === ProcessKiller::QUERY ? 'Query stopped' : 'Connection closed')." (process $pid, {$row['command']}, {$row['time']}s)", ['pid' => $pid, 'mode' => $mode] + $this->about($row));

        return response()->json(['ok' => true, 'message' => $mode === ProcessKiller::QUERY ? "Query of process $pid stopped." : "Connection $pid closed."]);
    }

    /** What the thread was doing, for the audit entry. */
    private function about(?array $row): array
    {
        return $row ? [
            'mysql_user' => $row['user'], 'host' => $row['host'], 'db' => $row['db'], 'command' => $row['command'],
            'seconds' => $row['time'], 'query' => $row['query'],
        ] : [];
    }
}
