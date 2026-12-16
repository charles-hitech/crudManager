<?php

namespace Modules\Settings\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Modules\Settings\Models\AppNotification;

/** The bell and the full notifications page: the signed-in user's own notifications (newest first) and how many are unread. */
class NotificationInboxController extends Controller
{
    /** Filter groups for the full page: group key => [label, event keys]. */
    public const GROUPS = [
        'jobs' => ['Jobs & sync', ['cron_failed', 'sync_result', 'shopify_version']],
        'system' => ['System & integrations', ['system', 'backup', 'api_failed', 'queue_failed']],
        'security' => ['Security', ['login_locked', 'login_blocked', 'login_failed', 'pin_failed', 'security_scan', '2fa_required', 'new_login']],
        'database' => ['Database', ['db_changes', 'db_error']],
        'access' => ['Users & roles', ['user_changes']],
    ];

    private function map(AppNotification $n): array
    {
        return [
            'id' => $n->id, 'event' => $n->event, 'title' => $n->title, 'body' => $n->body, 'url' => $n->url,
            'read' => $n->read_at !== null, 'at' => $n->created_at?->toIso8601String(),
        ];
    }

    /** The group an event belongs to; anything else (custom messages) is "other". */
    public static function groupOf(?string $event): string
    {
        foreach (self::GROUPS as $key => [, $events]) {
            if (in_array($event, $events, true)) {
                return $key;
            }
        }

        return 'other';
    }

    public function index(Request $request)
    {
        $limit = max(1, min(50, (int) $request->query('limit', 5)));
        $q = AppNotification::query()->where('user_id', $request->user()->id);

        return response()->json([
            'unread' => (clone $q)->whereNull('read_at')->count(),
            'items' => (clone $q)->orderByDesc('id')->limit($limit)->get()->map(fn ($n) => $this->map($n))->all(),
        ])->header('Cache-Control', 'no-store');
    }

    /** The full page: filters (status, group, search) and pagination, all on the server. */
    public function page(Request $request)
    {
        $base = AppNotification::query()->where('user_id', $request->user()->id);
        $status = $request->query('status') === 'unread' ? 'unread' : 'all';
        $group = (string) $request->query('type', '');
        $search = trim((string) $request->query('search', ''));
        $per = (int) $request->query('per_page', 10);
        $per = in_array($per, [10, 25, 50, 100], true) ? $per : 10;
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date_from')) ? (string) $request->query('date_from') : '';
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date_to')) ? (string) $request->query('date_to') : '';

        $q = clone $base;
        if ($from !== '') {
            $q->where('created_at', '>=', $from.' 00:00:00');
        }
        if ($to !== '') {
            $q->where('created_at', '<=', $to.' 23:59:59');
        }
        if ($status === 'unread') {
            $q->whereNull('read_at');
        }
        if ($group !== '') {
            $events = self::GROUPS[$group][1] ?? null;
            if ($events !== null) {
                $q->whereIn('event', $events);
            } else { // "other" = everything that is not in a group
                $q->where(fn ($w) => $w->whereNull('event')->orWhereNotIn('event', collect(self::GROUPS)->pluck(1)->flatten()->all()));
            }
        }
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($search, 0, 80)).'%';
            $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('body', 'like', $like));
        }

        $counts = (clone $base)->selectRaw('event, count(*) as n')->groupBy('event')->pluck('n', 'event');
        $byGroup = [];
        foreach ($counts as $event => $n) {
            $g = self::groupOf($event);
            $byGroup[$g] = ($byGroup[$g] ?? 0) + $n;
        }

        $page = $q->orderByDesc('id')->paginate($per)->withQueryString();

        return Inertia::render('Settings::Notifications/Index', [
            'items' => $page->through(fn ($n) => $this->map($n)),
            'unread' => (clone $base)->whereNull('read_at')->count(),
            'groups' => collect(self::GROUPS)->map(fn ($g, $k) => ['key' => $k, 'label' => $g[0], 'count' => $byGroup[$k] ?? 0])->values()
                ->push(['key' => 'other', 'label' => 'Other', 'count' => $byGroup['other'] ?? 0])->all(),
            'filters' => ['status' => $status, 'type' => $group, 'search' => $search, 'per_page' => $per, 'date_from' => $from, 'date_to' => $to],
        ]);
    }

    /** Delete the user's own notifications: {ids: [..]}, or {scope: 'read'} (only the read ones), or {scope: 'all'}. */
    public function clear(Request $request)
    {
        $data = $request->validate(['ids' => ['nullable', 'array', 'max:500'], 'ids.*' => ['integer'], 'scope' => ['nullable', 'in:read,all']]);
        $q = AppNotification::query()->where('user_id', $request->user()->id);
        if (($data['scope'] ?? null) === 'read') {
            $q->whereNotNull('read_at');
        } elseif (($data['scope'] ?? null) !== 'all') {
            $q->whereIn('id', $data['ids'] ?? []);
        }
        // Soft delete: the row stays with who deleted it and when (the 30 day cleanup removes it for good).
        $deleted = $q->update(['deleted_at' => now(), 'deleted_by' => $request->user()->id]);

        return response()->json(['ok' => true, 'deleted' => $deleted]);
    }

    /** {ids: [..]} marks those read; {all: true} marks every unread one. */
    public function read(Request $request)
    {
        $data = $request->validate(['ids' => ['nullable', 'array'], 'ids.*' => ['integer'], 'all' => ['nullable', 'boolean']]);
        $q = AppNotification::query()->where('user_id', $request->user()->id)->whereNull('read_at');
        if (empty($data['all'])) {
            $q->whereIn('id', $data['ids'] ?? []);
        }
        $q->update(['read_at' => now()]);

        return $this->index($request);
    }
}
