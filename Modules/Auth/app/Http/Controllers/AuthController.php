<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AttemptLimiter;
use App\Support\LoginAlerts;
use App\Support\LoginBlocklist;
use App\Support\LoginDevices;
use App\Support\LoginThrottle;
use App\Support\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Modules\Company\Models\Company;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Models\AppSetting;

/**
 * Replicates the legacy login.php / login-post.php / logout.php flow:
 * Auth::attempt() does bcrypt verify + last_login_at touch + session
 * regen (all handled natively by Laravel's session guard), redirecting
 * to the originally-intended URL (Laravel's intended-url session
 * mechanism, set automatically by the 'auth' middleware) or "/" if none.
 */
class AuthController extends Controller
{
    public function showLogin(Request $request)
    {
        if (Auth::check()) {
            return redirect('/');
        }

        // A refresh while locked keeps the Sign in button disabled with the time that is left.
        return Inertia::render('Auth::Login', [
            'lockSeconds' => LoginThrottle::remaining((string) $request->ip()),
            'rememberDays' => AppSetting::rememberDays(),
        ]);
    }

    /** Redirect back to the login page with the lock message + seconds (the page disables Sign in and counts down). */
    private function lockedResponse(int $seconds)
    {
        return redirect('/login')
            ->with('login_error', "Too many failed attempts. Try again in {$seconds} seconds.")
            ->with('login_lock', $seconds);
    }

    public function login(Request $request)
    {
        $ip = (string) $request->ip();

        // Locked IP: refuse before looking at the credentials, so a right password cannot be used to test the lock.
        if (($left = LoginThrottle::remaining($ip)) > 0) {
            app(ActivityLogger::class)->warning("Login refused: IP {$ip} is locked for {$left}s after too many failed attempts", 'auth');

            return $this->lockedResponse($left);
        }

        // Accept the new "login" field (username or email); fall back to legacy "email".
        $login = mb_strtolower(trim((string) ($request->input('login') ?? $request->input('email'))));
        $password = (string) $request->input('password');

        if ($login === '' || $password === '') {
            return redirect('/login')->with('login_error', 'Username/email and password are required.');
        }

        $column = str_contains($login, '@') ? 'email' : 'username';
        $user = User::with('roleModel')->where($column, $login)->first();

        // Unknown user and wrong password are indistinguishable to the caller (and both count as a wrong attempt).
        if (! $user || ! Hash::check($password, $user->password)) {
            LoginAlerts::failed($ip, $user, 'password', $login);
            LoginBlocklist::strike($ip, 'wrong password / unknown user', $user, $login, 'password');
            if ($lock = LoginThrottle::fail($ip)) {
                app(ActivityLogger::class)->warning("Login locked: IP {$ip} blocked for {$lock}s after ".LoginThrottle::MAX_ATTEMPTS.' failed attempts', 'auth');
                LoginAlerts::locked($ip, $lock);

                return $this->lockedResponse($lock);
            }

            return redirect('/login')->with('login_error', 'Invalid username/email or password. '.AttemptLimiter::leftText(LoginThrottle::attemptsLeft($ip)).'.');
        }

        // Correct credentials but deactivated account (or role): refuse to sign in.
        if (! $user->canAuthenticate()) {
            return redirect('/login')->with('login_error', $user->authBlockedMessage());
        }

        // Correct credentials but from an IP that is not on this user's whitelist. Counts as a wrong attempt, so a
        // blocked network cannot keep trying passwords.
        if (! $user->ipAllowed($ip)) {
            app(ActivityLogger::class)->warning("Login refused: \"{$user->username}\" is not allowed from IP {$ip} (IP whitelist)", 'auth');
            LoginAlerts::failed($ip, $user, 'ip');
            LoginBlocklist::strike($ip, 'sign-in from a non-whitelisted IP', $user, $login, 'ip');
            if ($lock = LoginThrottle::fail($ip)) {
                LoginAlerts::locked($ip, $lock);

                return $this->lockedResponse($lock);
            }

            return redirect('/login')->with('login_error', $user->ipBlockedMessage($ip));
        }

        // Two-factor on: the password alone does not sign in. Park the user in the session and ask for the code.
        // The wrong-attempt counter is only cleared once the code is right too.
        if ($user->hasTwoFactor()) {
            $request->session()->regenerate();
            $request->session()->put(self::PENDING_KEY, [
                'id' => $user->id,
                'remember' => $request->boolean('remember'),
                'expires' => now()->addMinutes(self::PENDING_MINUTES)->getTimestamp(),
            ]);

            return redirect('/login/two-factor');
        }

        LoginThrottle::clear($ip);
        LoginBlocklist::reset($ip);

        return $this->signIn($request, $user, $request->boolean('remember'));
    }

    /** Session key that holds the user who passed the password step but still owes the two-factor code. */
    private const PENDING_KEY = 'two_factor_pending';

    private const PENDING_MINUTES = 5;

    /** The user waiting for their two-factor code, or null (nothing pending, expired, or the account is no longer allowed in). */
    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING_KEY);
        if (! is_array($pending) || ($pending['expires'] ?? 0) < now()->getTimestamp()) {
            $request->session()->forget(self::PENDING_KEY);

            return null;
        }

        $user = User::with('roleModel')->find($pending['id'] ?? 0);
        if (! $user || ! $user->hasTwoFactor() || ! $user->canAuthenticate() || ! $user->ipAllowed($request->ip())) {
            $request->session()->forget(self::PENDING_KEY);

            return null;
        }

        return $user;
    }

    /** Second login step page: asks for the authenticator code (or a recovery code). */
    public function showTwoFactor(Request $request)
    {
        if (Auth::check()) {
            return redirect('/');
        }
        if (! $this->pendingUser($request)) {
            return redirect('/login')->with('login_error', 'Your sign-in expired. Please sign in again.');
        }

        return Inertia::render('Auth::TwoFactor', ['lockSeconds' => LoginThrottle::remaining((string) $request->ip())]);
    }

    public function verifyTwoFactor(Request $request)
    {
        $ip = (string) $request->ip();

        if (($left = LoginThrottle::remaining($ip)) > 0) {
            return back()->with('login_error', "Too many failed attempts. Try again in {$left} seconds.")->with('login_lock', $left);
        }

        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect('/login')->with('login_error', 'Your sign-in expired. Please sign in again.');
        }

        if (! TwoFactor::check($user, (string) $request->input('code'))) {
            LoginAlerts::failed($ip, $user, '2fa');
            LoginBlocklist::strike($ip, 'wrong two-factor code', $user, null, '2fa');
            if ($lock = LoginThrottle::fail($ip)) {
                app(ActivityLogger::class)->warning("Two-factor locked: IP {$ip} blocked for {$lock}s after too many wrong codes", 'auth');
                LoginAlerts::locked($ip, $lock);
                $request->session()->forget(self::PENDING_KEY);

                return redirect('/login')
                    ->with('login_error', "Too many failed attempts. Try again in {$lock} seconds.")
                    ->with('login_lock', $lock);
            }

            return back()->with('login_error', 'That code is not right. '.AttemptLimiter::leftText(LoginThrottle::attemptsLeft($ip)).'.');
        }

        $remember = (bool) ($request->session()->get(self::PENDING_KEY)['remember'] ?? false);
        $request->session()->forget(self::PENDING_KEY);
        LoginThrottle::clear($ip);
        LoginBlocklist::reset($ip);

        return $this->signIn($request, $user, $remember);
    }

    /** Final step shared by both login paths: start the session, stamp the last login, go where the user was heading. */
    private function signIn(Request $request, User $user, bool $remember)
    {
        // "Remember me": Laravel's recaller cookie (backed by users.remember_token), kept for the number of days set in
        // Settings > General (default 30; Laravel's own default would be 400 days).
        Auth::guard()->setRememberDuration(60 * 24 * AppSetting::rememberDays());
        Auth::login($user, $remember);
        $request->session()->regenerate();
        // Quiet + no timestamp bump, so "Updated" on the user details only reflects real edits.
        $user->timestamps = false;
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        $user->timestamps = true;
        LoginDevices::record($request, $user); // new device / network => alert (never throws)

        return redirect()->intended('/');
    }

    /**
     * Accent colour for the login page while someone types their username/email, so the page
     * already shows their company's theme. Always answers with a colour (default when the user is
     * unknown or has no active company), so an unknown name looks the same as a known one.
     */
    public function accent(Request $request)
    {
        $default = 'emerald';
        $login = trim((string) $request->query('login', ''));
        if ($login === '') {
            return response()->json(['accent' => $default]);
        }

        $user = User::where(str_contains($login, '@') ? 'email' : 'username', $login)->first();
        $accent = null;

        if ($user) {
            $active = Company::where('is_active', true);
            if (! $user->seesAllCompanies()) {
                $active->whereIn('id', DB::table('company_user')->where('user_id', $user->id)->select('company_id'));
            }
            $companies = $active->orderBy('name')->get(['id', 'accent']);
            // Same pick as CurrentCompany::current(): the company they last used, else the first one.
            $company = $companies->firstWhere('id', (int) $user->current_company_id) ?? $companies->first();
            $accent = $company?->accent;
        }

        return response()->json(['accent' => $accent ?: $default]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
