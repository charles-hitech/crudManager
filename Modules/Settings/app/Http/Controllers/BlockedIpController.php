<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\IpWhitelist;
use App\Support\LoginBlocklist;
use App\Support\LoginTrust;
use Illuminate\Http\Request;
use Modules\Core\Services\ActivityLogger;

/** Login Security: block / unblock an IP and the trusted-IP list ("unblock permanently"). Super admin only. */
class BlockedIpController extends Controller
{
    private function guard(Request $request): string
    {
        abort_unless($request->user()?->isSuperAdmin(), 403, 'Only super admins can manage blocked IPs.');

        return (string) $request->user()->username;
    }

    public function store(Request $request)
    {
        $actor = $this->guard($request);
        $ip = trim((string) $request->input('ip'));
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return back()->with('flash_message', "\"{$ip}\" is not a valid IP address.")->with('flash_type', 'danger');
        }
        if ($ip === (string) $request->ip()) {
            return back()->with('flash_message', 'You cannot block the IP you are using right now.')->with('flash_type', 'danger');
        }
        if (LoginTrust::isTrusted($ip)) {
            return back()->with('flash_message', "{$ip} is a trusted IP. Remove it from Trusted IPs first.")->with('flash_type', 'danger');
        }
        LoginBlocklist::block($ip, $actor);
        app(ActivityLogger::class)->warning("IP {$ip} blacklisted by {$actor}", 'auth');

        return back()->with('flash_message', "IP {$ip} is blocked.")->with('flash_type', 'success');
    }

    /** Unblock; with trust=1 the IP is also added to the trusted list so it is never counted or blocked again. */
    public function destroy(Request $request)
    {
        $actor = $this->guard($request);
        $ip = $request->validate(['ip' => ['required', 'ip'], 'trust' => ['sometimes', 'boolean']])['ip'];

        LoginBlocklist::unblock($ip, $actor);
        app(ActivityLogger::class)->warning("IP {$ip} removed from the blacklist by {$actor}", 'auth');
        if ($request->boolean('trust')) {
            LoginTrust::add($ip, $actor, 'Unblocked permanently');
            app(ActivityLogger::class)->warning("IP {$ip} added to the trusted IPs by {$actor}", 'auth');

            return back()->with('flash_message', "IP {$ip} is unblocked and trusted: it will never be locked or blocked again.")->with('flash_type', 'success');
        }

        return back()->with('flash_message', "IP {$ip} is unblocked.")->with('flash_type', 'success');
    }

    public function trust(Request $request)
    {
        $actor = $this->guard($request);
        $data = $request->validate(['entry' => ['required', 'string', 'max:49'], 'note' => ['nullable', 'string', 'max:160']]);
        $entry = trim($data['entry']);
        if (! IpWhitelist::validate($entry)) {
            return back()->with('flash_message', "\"{$entry}\" is not a valid IP address or range (like 203.0.113.0/24).")->with('flash_type', 'danger');
        }
        LoginTrust::add($entry, $actor, $data['note'] ?? null);
        if (filter_var($entry, FILTER_VALIDATE_IP)) {
            LoginBlocklist::unblock($entry, $actor);
        }
        app(ActivityLogger::class)->warning("IP {$entry} added to the trusted IPs by {$actor}", 'auth');

        return back()->with('flash_message', "{$entry} is trusted: it will never be locked or blocked.")->with('flash_type', 'success');
    }

    public function untrust(Request $request)
    {
        $actor = $this->guard($request);
        $entry = trim((string) $request->validate(['entry' => ['required', 'string', 'max:49']])['entry']);
        LoginTrust::remove($entry, $actor);
        app(ActivityLogger::class)->warning("IP {$entry} removed from the trusted IPs by {$actor}", 'auth');

        return back()->with('flash_message', "{$entry} is no longer trusted.")->with('flash_type', 'success');
    }
}
