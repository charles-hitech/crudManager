<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\LaravelLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Modules\Core\Services\ActivityLogger;

/** Settings -> Laravel Log: newest entries of storage/logs + manual clear. */
class LaravelLogController extends Controller
{
    private const LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    public function index(Request $request)
    {
        $level = $request->query('level');
        $search = trim((string) $request->query('q', ''));
        $date = fn ($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? $v : null;
        $from = $date($request->query('from'));
        $to = $date($request->query('to'));

        $perPage = (int) $request->query('per_page', 20);
        $perPage = in_array($perPage, [20, 50, 100, 200, 500], true) ? $perPage : 20;
        $all = LaravelLog::entries(5000, $level ?: null, $search ?: null, $from, $to);
        $total = count($all);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, (int) $request->query('page', 1)), $totalPages);

        return Inertia::render('Settings::LaravelLog/Index', [
            'pageTitle' => 'Laravel Log',
            'entries' => array_slice($all, ($page - 1) * $perPage, $perPage),
            'total' => $total,
            'page' => $page,
            'totalPages' => $totalPages,
            'perPage' => $perPage,
            'level' => $level,
            'q' => $search,
            'from' => $from,
            'to' => $to,
            'levels' => self::LEVELS,
            'size' => LaravelLog::size(),
            'lastCleared' => LaravelLog::lastCleared(),
            'modified' => LaravelLog::modified(),
            'canWrite' => Gate::allows('menu-write', 'settings-log'),
        ]);
    }

    /** Write a test entry of the chosen level (or one of every level when level = "all"). */
    public function test(Request $request)
    {
        $data = $request->validate([
            'level' => ['required', 'in:all,'.implode(',', self::LEVELS)],
            'message' => ['nullable', 'string', 'max:500'],
        ]);
        $text = trim((string) ($data['message'] ?? '')) ?: 'Test log entry from Settings -> Laravel Log';
        $levels = $data['level'] === 'all' ? self::LEVELS : [$data['level']];

        foreach ($levels as $l) {
            Log::log($l, $text.' ['.strtoupper($l).', added '.now()->format('d M Y, H:i:s').']');
        }

        return back()->with('flash_message', count($levels) > 1 ? 'Test entries added for all levels.' : 'Test '.strtoupper($levels[0]).' entry added.')->with('flash_type', 'success');
    }

    /** Delete selected entries (one or many) from the log file. */
    public function destroyEntries(Request $request)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['string', 'size:16']]);
        $n = LaravelLog::deleteEntries($data['ids']);
        app(ActivityLogger::class)->info("Laravel log: {$n} entr".($n === 1 ? 'y' : 'ies').' deleted manually', 'settings');

        return back()->with('flash_message', $n ? "{$n} log entr".($n === 1 ? 'y' : 'ies').' deleted.' : 'Nothing deleted (entries were already removed).')->with('flash_type', $n ? 'success' : 'warning');
    }

    public function clear()
    {
        $freed = LaravelLog::clear('manual');
        app(ActivityLogger::class)->info('Laravel log cleared manually ('.round($freed / 1024, 1).' KB)', 'settings');

        return back()->with('flash_message', 'Laravel log cleared.')->with('flash_type', 'success');
    }
}
