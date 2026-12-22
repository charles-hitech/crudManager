<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\LoginSecurityEvent;
use App\Support\LoginBlocklist;
use App\Support\LoginPolicy;
use App\Support\LoginSecurityLog;
use App\Support\LoginTrust;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Models\AppSetting;

/** Login Security menu (super admin only, menu key "login-security"): attempts, locks, blacklist, block / unblock history. */
class LoginSecurityController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $f = [
            'q' => trim((string) $request->query('q', '')),
            'event' => (string) $request->query('event', ''),
            'device' => (string) $request->query('device', ''),
            'date_from' => (string) $request->query('date_from', ''),
            'date_to' => (string) $request->query('date_to', ''),
            'per_page' => in_array((int) $request->query('per_page'), [10, 25, 50, 100], true) ? (int) $request->query('per_page') : 25,
            'tab' => in_array($request->query('tab'), ['blocked', 'trusted'], true) ? $request->query('tab') : 'events',
        ];

        $q = LoginSecurityEvent::query()->orderByDesc('id');
        if ($f['q'] !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $f['q']).'%';
            $q->where(fn ($w) => $w->where('ip', 'like', $like)->orWhere('username_typed', 'like', $like)->orWhere('user_agent', 'like', $like)->orWhere('actor', 'like', $like));
        }
        if (isset(LoginSecurityLog::EVENTS[$f['event']])) {
            $q->where('event', $f['event']);
        } elseif ($f['event'] === 'attempts') {
            $q->whereIn('event', LoginSecurityLog::ATTEMPTS);
        }
        if (in_array($f['device'], ['desktop', 'mobile', 'tablet', 'bot'], true)) {
            $q->where('device', $f['device']);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['date_from'])) {
            $q->where('created_at', '>=', $f['date_from'].' 00:00:00');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['date_to'])) {
            $q->where('created_at', '<=', $f['date_to'].' 23:59:59');
        }

        $events = $q->paginate($f['per_page'])->withQueryString()->through(fn ($e) => [
            'id' => $e->id, 'at' => $e->created_at?->toIso8601String(), 'event' => $e->event,
            'ip' => $e->ip, 'user_id' => $e->user_id, 'username' => $e->username_typed,
            'browser' => $e->browser, 'os' => $e->os, 'device' => $e->device, 'user_agent' => $e->user_agent,
            'language' => $e->accept_language, 'path' => $e->path, 'strikes' => $e->strikes,
            'lock_seconds' => $e->lock_seconds, 'actor' => $e->actor, 'note' => $e->note,
        ]);

        return Inertia::render('Settings::LoginSecurity/Index', [
            'events' => $events,
            'blocked' => LoginBlocklist::blocked(),
            'trusted' => LoginTrust::all(),
            'stats' => $this->stats(),
            'policy' => LoginPolicy::all(),
            'labels' => array_map(fn ($v) => ['label' => $v[0], 'tone' => $v[1]], LoginSecurityLog::EVENTS),
            'filters' => $f,
            'retainDays' => LoginSecurityLog::RETAIN_DAYS,
            'canWrite' => Gate::allows('menu-write', 'login-security'),
            'myIp' => (string) $request->ip(),
        ]);
    }

    /** Protection numbers (lock after, block after, auto-unblock hours, block local IPs). Super admin, master password checked by the route. */
    public function savePolicy(Request $request)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        $data = $request->validate([
            'login_lock_after' => ['required', 'integer', 'min:'.LoginPolicy::LOCK_MIN, 'max:'.LoginPolicy::LOCK_MAX],
            'login_block_after' => ['required', 'integer', 'min:0', 'max:'.LoginPolicy::BLOCK_MAX],
            'login_unblock_after_hours' => ['required', 'integer', 'min:0', 'max:'.LoginPolicy::UNBLOCK_MAX],
            'login_block_local' => ['sometimes', 'boolean'],
        ]);
        if ((int) $data['login_block_after'] > 0 && (int) $data['login_block_after'] <= (int) $data['login_lock_after']) {
            return back()->withErrors(['login_block_after' => 'Use 0 (never), or a number above the lock number.']);
        }
        AppSetting::setMany([
            'login_lock_after' => (string) $data['login_lock_after'],
            'login_block_after' => (string) $data['login_block_after'],
            'login_unblock_after_hours' => (string) $data['login_unblock_after_hours'],
            'login_block_local' => $request->boolean('login_block_local') ? '1' : '0',
        ]);
        app(ActivityLogger::class)->warning('Login protection changed by '.$request->user()->username.': lock after '.$data['login_lock_after'].', block after '.$data['login_block_after'].', unblock after '.$data['login_unblock_after_hours'].' h', 'auth');

        return back()->with('flash_message', 'Login protection saved.')->with('flash_type', 'success');
    }

    /** @return array<string, mixed> */
    private function stats(): array
    {
        try {
            $since = now()->subDay();
            $day = LoginSecurityEvent::where('created_at', '>=', $since);
            $top = (clone $day)->whereIn('event', LoginSecurityLog::ATTEMPTS)->selectRaw('ip, count(*) as n')->groupBy('ip')->orderByDesc('n')->limit(5)->get()
                ->map(fn ($r) => ['ip' => $r->ip, 'n' => (int) $r->n])->all();

            return [
                'blocked' => LoginBlocklist::blockedCount(),
                'attempts_24h' => (clone $day)->whereIn('event', LoginSecurityLog::ATTEMPTS)->count(),
                'locks_24h' => (clone $day)->where('event', 'locked')->count(),
                'ips_24h' => (clone $day)->whereIn('event', LoginSecurityLog::ATTEMPTS)->distinct()->count('ip'),
                'top_ips' => $top,
            ];
        } catch (\Throwable) {
            return ['blocked' => 0, 'attempts_24h' => 0, 'locks_24h' => 0, 'ips_24h' => 0, 'top_ips' => []];
        }
    }
}
