<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireMasterPin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Services\SchemaAudit;
use Modules\Settings\Services\SecurityAlerts;
use Modules\Settings\Services\SecurityScanner;
use Modules\Settings\Services\SecurityStore;

/**
 * System Monitor > Security: scan now (chunked, so a short PHP time limit is fine), accept the trusted baseline, ignore a finding,
 * peek at a flagged file. System super admin only; accepting a baseline and ignoring need the master password and are audit-logged.
 */
class SecurityScanController extends Controller
{
    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()?->canManageMaintenance(), 403, 'Only a system super admin can use the security scan.');
    }

    /** @return array<string,mixed> */
    public static function payload(): array
    {
        $state = SecurityStore::state();
        $ignored = [];
        foreach (SecurityStore::ignored() as $id => $m) {
            $ignored[] = ['id' => $id] + $m;
        }

        return [
            'last' => SecurityStore::last(),
            'running' => $state ? ['done' => (int) $state['i'], 'total' => count($state['list'])] : null,
            'baseline' => collect(SecurityStore::baseline())->except(['files', 'accepted'])->all() + ['files' => count(SecurityStore::baseline()['files'])],
            'ignored' => $ignored,
            'can_accept' => SecurityStore::lastHashesAt() > 0 && time() - SecurityStore::lastHashesAt() < 3600,
        ];
    }

    public function status(Request $request): JsonResponse
    {
        $this->authorizeManage($request);

        return response()->json(self::payload())->header('Cache-Control', 'no-store');
    }

    /** POST {restart?}: works for about 20 seconds; the page calls it again until "done". */
    public function scan(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $restart = $request->boolean('restart');
        $request->session()->save();
        @set_time_limit(60);
        if ($restart) {
            SchemaAudit::record($request, 'security', 'scan_started', 'Security scan started manually (Scan now).', [], ActivityLogger::INFO);
        }
        $r = SecurityScanner::make()->step(18, $restart);
        if ($r['done']) {
            SecurityAlerts::handle($r['result'], 'manual');
            SchemaAudit::record($request, 'security', 'scan', "Security scan: {$r['result']['status']} ({$r['result']['counts']['critical']} critical, {$r['result']['counts']['high']} high)", ['files' => $r['result']['files']], ActivityLogger::INFO);
        }

        return response()->json(['done' => $r['done'], 'progress' => $r['progress']] + self::payload());
    }

    /** POST: freeze the state of the tracked files as trusted (master password). */
    public function baseline(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }
        $files = SecurityStore::lastHashes();
        if (! $files || ! self::payload()['can_accept']) {
            return response()->json(['success' => false, 'message' => 'Run a scan first (the baseline is taken from the latest scan, at most an hour old).'], 422);
        }
        SecurityStore::saveBaseline($files, SecurityStore::lastAccepted(), $request->user()?->username);
        SchemaAudit::record($request, 'security', 'baseline_accepted', 'Security baseline accepted: '.count($files).' tracked files are now trusted.', ['files' => count($files)]);
        // The frozen state is now the reference: refresh the result (integrity findings disappear) without waiting for the next scan.
        $r = SecurityScanner::make()->run(120);
        SecurityAlerts::handle($r, 'baseline');

        return response()->json(['success' => true] + self::payload());
    }

    /** POST {id} or {ids[]}: hide findings (master password). One scan refresh at the end, however many. */
    public function ignore(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $d = $request->validate(['id' => ['nullable', 'string', 'regex:/^[a-f0-9]{16}$/'], 'ids' => ['nullable', 'array', 'max:500'], 'ids.*' => ['string', 'regex:/^[a-f0-9]{16}$/']]);
        $ids = array_values(array_unique(array_filter([...($d['ids'] ?? []), $d['id'] ?? null])));
        if (! $ids) {
            return response()->json(['success' => false, 'message' => 'Nothing selected.'], 422);
        }
        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }
        $byId = collect(SecurityStore::last()['findings'] ?? [])->keyBy('id');
        $done = 0;
        foreach ($ids as $id) {
            $f = $byId->get($id);
            if (! $f) {
                continue;
            }
            SecurityStore::ignore($id, ['path' => $f['path'], 'rule' => $f['rule'], 'severity' => $f['severity'], 'message' => mb_substr((string) $f['message'], 0, 160), 'at' => now()->toDateTimeString(), 'by' => $request->user()?->username]);
            $done++;
        }
        if (! $done) {
            return response()->json(['success' => false, 'message' => 'Those findings are not in the latest scan any more.'], 404);
        }
        $one = $done === 1 ? $byId->get($ids[0]) : null;
        SchemaAudit::record($request, 'security', 'finding_ignored', $one
            ? "Security finding ignored: {$one['rule']}".($one['path'] !== '' ? " in {$one['path']}" : '').' - '.mb_substr((string) $one['message'], 0, 100)
            : "Security findings ignored in bulk: {$done}", ['ids' => array_slice($ids, 0, 50)]);
        $r = SecurityScanner::make()->run(120);
        SecurityAlerts::handle($r, 'ignore');

        return response()->json(['success' => true, 'ignored' => $done] + self::payload());
    }

    public function unignore(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $d = $request->validate(['id' => ['required', 'string', 'regex:/^[a-f0-9]{16}$/']]);
        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }
        SecurityStore::unignore($d['id']);
        SchemaAudit::record($request, 'security', 'finding_unignored', 'Security finding un-ignored.', ['id' => $d['id']]);
        $r = SecurityScanner::make()->run(120);
        SecurityAlerts::handle($r, 'ignore');

        return response()->json(['success' => true] + self::payload());
    }

    /** GET ?id=: a few lines around the flagged code (escaped by the page, secrets masked, capped). */
    public function finding(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $id = (string) $request->query('id');
        $f = collect(SecurityStore::last()['findings'] ?? [])->firstWhere('id', $id);
        if (! $f) {
            return response()->json(['success' => false, 'message' => 'Not in the latest scan.'], 404);
        }

        return response()->json(['success' => true, 'finding' => $f, 'snippet' => SecurityScanner::make()->snippet($f)])->header('Cache-Control', 'no-store');
    }
}
