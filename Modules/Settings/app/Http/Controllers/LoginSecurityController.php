<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\LoginBlocklist;
use App\Support\LoginProtection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Modules\Core\Services\ActivityLogger;

/**
 * Login Security (menu "login-security", super admin only): every unauthorized sign-in with who tried it and from which
 * browser, the IPs blocked for good, and the trusted IPs. The numbers (lock / block after N) live in Settings > General.
 */
class LoginSecurityController extends Controller
{
    private const KINDS = ['failed', 'locked', 'blocked', 'unblocked', 'trusted'];

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), ['attempts', 'blocked', 'trusted'], true) ? $request->query('tab') : 'attempts';
        $per = in_array((int) $request->query('per_page'), [10, 25, 50, 100], true) ? (int) $request->query('per_page') : 25;
        $search = trim((string) $request->query('search', ''));
        $what = in_array($request->query('what'), self::KINDS, true) ? $request->query('what') : '';
        $device = in_array($request->query('device'), ['desktop', 'mobile'], true) ? $request->query('device') : '';
        $from = $this->date($request->query('from'));
        $to = $this->date($request->query('to'));

        $day = now()->subDay();
        $top = DB::table('login_security_events')->where('kind', 'failed')->where('created_at', '>=', $day)
            ->select('ip', DB::raw('count(*) as n'))->groupBy('ip')->orderByDesc('n')->limit(5)->get();

        $props = [
            'tab' => $tab,
            'protection' => LoginProtection::all(),
            'stats' => [
                'blocked' => DB::table('blocked_ips')->count(),
                'attempts' => DB::table('login_security_events')->where('kind', 'failed')->where('created_at', '>=', $day)->count(),
                'locks' => DB::table('login_security_events')->where('kind', 'locked')->where('created_at', '>=', $day)->count(),
                'trusted' => DB::table('trusted_ips')->count(),
            ],
            'top' => $top->map(fn ($r) => ['ip' => $r->ip, 'n' => (int) $r->n])->all(),
            'your_ip' => (string) $request->ip(),
            'filters' => ['search' => $search, 'what' => $what, 'device' => $device, 'from' => $from, 'to' => $to, 'per_page' => $per],
            'blocked' => DB::table('blocked_ips')->orderByDesc('blocked_at')->get()->map(fn ($r) => [
                'id' => $r->id, 'ip' => $r->ip, 'reason' => $r->reason, 'attempts' => (int) $r->attempts, 'by' => $r->blocked_by,
                'user_agent' => $r->user_agent, 'at' => $this->iso($r->blocked_at), 'private' => LoginProtection::isPrivate($r->ip),
            ])->all(),
            'trusted' => DB::table('trusted_ips')->orderByDesc('created_at')->get()->map(fn ($r) => [
                'id' => $r->id, 'ip' => $r->ip, 'note' => $r->note, 'by' => $r->added_by, 'at' => $this->iso($r->created_at),
            ])->all(),
        ];

        $q = DB::table('login_security_events')->orderByDesc('id');
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $search).'%';
            $q->where(fn ($w) => $w->where('ip', 'like', $like)->orWhere('username_tried', 'like', $like)->orWhere('browser', 'like', $like)->orWhere('os', 'like', $like)->orWhere('by', 'like', $like));
        }
        if ($what !== '') {
            $q->where('kind', $what);
        }
        if ($device !== '') {
            $q->where('device', $device);
        }
        if ($from) {
            $q->where('created_at', '>=', $from.' 00:00:00');
        }
        if ($to) {
            $q->where('created_at', '<=', $to.' 23:59:59');
        }
        $page = $q->paginate($per)->withQueryString();
        $props['events'] = $page->through(fn ($r) => [
            'id' => $r->id, 'at' => $this->iso($r->created_at), 'kind' => $r->kind, 'step' => $r->step, 'ip' => $r->ip, 'typed' => $r->username_tried,
            'browser' => $r->browser, 'os' => $r->os, 'device' => $r->device, 'user_agent' => $r->user_agent,
            'attempt_no' => $r->attempt_no, 'lock_seconds' => $r->lock_seconds, 'by' => $r->by,
            'user_id' => $r->user_id, 'language' => $r->language, 'path' => $r->path,
        ]);

        return Inertia::render('Settings::LoginSecurity/Index', $props);
    }

    public function block(Request $request)
    {
        $data = $request->validate(['ip' => ['required', 'ip'], 'reason' => ['nullable', 'string', 'max:200']]);
        $ip = $data['ip'];
        if ($ip === (string) $request->ip()) {
            return back()->with('flash_message', 'That is your own IP address: blocking it would lock you out.')->with('flash_type', 'danger');
        }
        $by = (string) $request->user()->username;
        if (! LoginBlocklist::block($ip, ($data['reason'] ?? '') !== '' ? $data['reason'] : 'Blocked by an administrator', 0, null, $by)) {
            return back()->with('flash_message', "{$ip} is already blocked.")->with('flash_type', 'warning');
        }
        app(ActivityLogger::class)->warning("Login Security: {$by} blocked IP {$ip}", 'auth');

        return back()->with('flash_message', "{$ip} is blocked.")->with('flash_type', 'success');
    }

    public function unblock(Request $request)
    {
        $ip = $request->validate(['ip' => ['required', 'ip']])['ip'];
        $by = (string) $request->user()->username;
        LoginBlocklist::unblock($ip, $by);
        app(ActivityLogger::class)->warning("Login Security: {$by} unblocked IP {$ip}", 'auth');

        return back()->with('flash_message', "{$ip} is unblocked.")->with('flash_type', 'success');
    }

    public function trust(Request $request)
    {
        $data = $request->validate(['ip' => ['required', 'ip'], 'note' => ['nullable', 'string', 'max:200']]);
        $by = (string) $request->user()->username;
        if (! LoginBlocklist::trust($data['ip'], $data['note'] ?? null, $by)) {
            return back()->with('flash_message', "{$data['ip']} is already trusted.")->with('flash_type', 'warning');
        }
        app(ActivityLogger::class)->warning("Login Security: {$by} trusted IP {$data['ip']}", 'auth');

        return back()->with('flash_message', "{$data['ip']} is trusted: it is never locked or blocked.")->with('flash_type', 'success');
    }

    public function untrust(Request $request)
    {
        $ip = $request->validate(['ip' => ['required', 'ip']])['ip'];
        LoginBlocklist::untrust($ip);
        app(ActivityLogger::class)->warning("Login Security: {$request->user()->username} removed trusted IP {$ip}", 'auth');

        return back()->with('flash_message', "{$ip} is no longer trusted.")->with('flash_type', 'success');
    }

    private function date(mixed $v): string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    }

    private function iso(mixed $v): ?string
    {
        return $v ? \Illuminate\Support\Carbon::parse($v)->toIso8601String() : null;
    }
}
