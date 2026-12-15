<?php

namespace Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireMasterPin;
use App\Models\User;
use App\Support\AttemptLimiter;
use App\Support\Avatar;
use App\Support\IpWhitelist;
use App\Support\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Modules\Core\Services\ActivityLogger;

/**
 * "My Profile": own name/email, photo, login password, master password (PIN), two-factor login and delete account.
 * Every secret-touching action asks for the login password again.
 */
class ProfileController extends Controller
{
    public function show(Request $request)
    {
        $me = Auth::user()->load('roleModel');

        return Inertia::render('UserManagement::Profile', [
            'pageTitle' => 'My Profile',
            'profile' => [
                'name' => $me->name,
                'username' => $me->username,
                'email' => $me->email,
                'avatar_url' => $me->avatar_url,
                'role_name' => $me->roleLabel(),
                'last_login_at' => $me->last_login_at ? $me->last_login_at->format('d M Y H:i') : null,
            ],
            'hasMasterPin' => $me->hasMasterPin(),
            'canUseMasterPin' => $me->canUseMasterPin() && (\Modules\Settings\Models\AppSetting::ruleOn('allow_master_pin') || $me->hasMasterPin()),
            'twoFactor' => [
                'enabled' => $me->hasTwoFactor(),
                // A secret was generated but not confirmed yet (setup in progress).
                'pending' => ! $me->hasTwoFactor() && $me->two_factor_secret !== null,
                'recoveryLeft' => $me->hasTwoFactor() ? count((array) $me->two_factor_recovery_codes) : 0,
                'required' => $me->twoFactorRequired(),
                'policy' => $me->two_factor_policy ?: 'default',
                'available' => $me->twoFactorAvailable(),
                // Seconds the setup code box stays locked after 5 wrong codes (0 = not locked).
                'lockSeconds' => AttemptLimiter::remaining(self::setupKey($me)),
            ],
            'recentLogins' => \App\Support\LoginDevices::recent($request, $me),
            // Super admins: their own sign-in IP whitelist (with the IP they are on now, so they cannot lock themselves out).
            'ipWhitelist' => $me->isSuperAdmin() && (\Modules\Settings\Models\AppSetting::ruleOn('allow_ip_restriction') || $me->hasIpRestriction()) ? ['ips' => $me->allowedIpList(), 'myIp' => request()->ip()] : null,
            // Super/system users cannot delete themselves from here.
            'canDelete' => ! $me->isSystemUser(),
        ]);
    }

    public function update(Request $request)
    {
        $me = Auth::user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($me->id)],
        ], ['email.unique' => 'This email is already in use.']);

        $me->fill($data)->save();

        return $this->done('Profile updated.');
    }

    public function updateAvatar(Request $request)
    {
        $request->validate(['avatar' => Avatar::rules(), 'remove_avatar' => ['boolean']]);

        $me = Auth::user();
        try {
            if ($request->hasFile('avatar')) {
                $new = Avatar::store($request->file('avatar'));
                Avatar::delete($me->avatar);
                $me->avatar = $new;
            } elseif ($request->boolean('remove_avatar')) {
                Avatar::delete($me->avatar);
                $me->avatar = null;
            }
        } catch (\Throwable $e) {
            return back()->withErrors(['avatar' => $e->getMessage()]);
        }
        $me->save();

        return $this->done('Profile picture updated.');
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ]);

        $me = Auth::user();
        $me->password = $data['password'];
        $me->save();

        return $this->done('Password changed successfully.');
    }

    // ---------------------------------------------------------------- master password

    /** Does the signed-in user have a master password? Lets the PIN box say "set one first" before anyone types. */
    public function pinStatus(Request $request)
    {
        return response()->json(['has_pin' => $request->user()->hasMasterPin(), 'allowed' => $request->user()->canUseMasterPin()])->header('Cache-Control', 'no-store');
    }

    /**
     * Live check used by the PIN box (PinField): is this the user's master password? Same rules as every PIN-guarded
     * action: a wrong one counts towards the 5 tries / 60 second lock and the answer carries "N attempts left".
     * Nothing is changed by this call; the real action checks the PIN again.
     */
    public function pinCheck(Request $request)
    {
        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }

        return response()->json(['valid' => true])->header('Cache-Control', 'no-store');
    }

    /** Show the saved PIN again, after the login password is entered. Sent back as a flash, never kept in props. */
    public function revealMaster(Request $request)
    {
        $me = $this->confirmPassword($request);
        abort_unless($me->canUseMasterPin(), 403, 'Master password is not enabled for your account.');
        if (! $me->hasMasterPin()) {
            return back()->withErrors(['password' => 'No master password is set yet.']);
        }
        app(ActivityLogger::class)->info("Master password viewed by \"{$me->username}\"", 'auth');

        return back()->with('revealed_pin', (string) $me->master_password);
    }

    public function saveMaster(Request $request)
    {
        $me = $this->confirmPassword($request);
        abort_unless($me->canUseMasterPin(), 403, 'Master password is not enabled for your account.');
        abort_unless(\Modules\Settings\Models\AppSetting::ruleOn('allow_master_pin') || $me->hasMasterPin(), 403, 'Master password is turned off for this company.');
        $data = $request->validate([
            'pin' => ['required', 'digits:4', 'confirmed'],
        ], ['pin.digits' => 'The master password must be exactly 4 digits.', 'pin.confirmed' => 'The two master passwords do not match.']);

        if ($me->hasMasterPin()) {
            $current = (string) $request->input('current_pin');
            if ($current === '' || ! hash_equals((string) $me->master_password, $current)) {
                throw ValidationException::withMessages(['current_pin' => 'The current master password is not right.']);
            }
        }

        $me->forceFill(['master_password' => $data['pin']])->save();
        app(ActivityLogger::class)->info("Master password changed by \"{$me->username}\"", 'auth');

        return $this->done('Master password saved.');
    }

    // ---------------------------------------------------------------- two-factor

    /** Start setup: new secret (not active until a first code is confirmed). Returns QR + manual key as a flash. */
    public function twoFactorEnable(Request $request)
    {
        $me = $this->confirmPassword($request);
        if (! $me->twoFactorAvailable()) {
            abort(403, 'Two-factor is not available for your account.');
        }
        if ($me->hasTwoFactor()) {
            return back()->withErrors(['password' => 'Two-factor is already on.']);
        }

        $me->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();

        return back();
    }

    /** QR + key for a setup in progress (fetched by the page, never put in the normal props). */
    public function twoFactorSetup()
    {
        $me = Auth::user();
        if ($me->hasTwoFactor() || $me->two_factor_secret === null) {
            return response()->json(['message' => 'Nothing to set up.'], 404);
        }
        $secret = (string) $me->two_factor_secret;

        return response()->json(['qr' => TwoFactor::qrDataUri(TwoFactor::otpUrl($me, $secret)), 'key' => $secret])
            ->header('Cache-Control', 'no-store');
    }

    public function twoFactorConfirm(Request $request)
    {
        $me = Auth::user();
        $request->validate(['code' => ['required', 'string']]);

        if (! $me->twoFactorAvailable()) {
            abort(403, 'Two-factor is not available for your account.');
        }
        if ($me->hasTwoFactor() || $me->two_factor_secret === null) {
            return back()->withErrors(['code' => 'Start the setup first.']);
        }

        // Same rule as sign-in: 5 wrong codes lock this box for 60 seconds (a locked box does not even look at the code).
        $key = self::setupKey($me);
        if (($left = AttemptLimiter::remaining($key)) > 0) {
            return back()->withErrors(['code' => "Too many wrong codes. Try again in {$left} seconds."]);
        }
        if (! TwoFactor::verify($me, (string) $me->two_factor_secret, (string) $request->input('code'))) {
            if ($lock = AttemptLimiter::fail($key)) {
                app(ActivityLogger::class)->warning("Two-factor setup locked for \"{$me->username}\" after too many wrong codes", 'auth');

                return back()->withErrors(['code' => "Too many wrong codes. Try again in {$lock} seconds."]);
            }

            return back()->withErrors(['code' => 'That code is not right. '.AttemptLimiter::leftText(AttemptLimiter::attemptsLeft($key)).'. Check the time on your phone.']);
        }
        AttemptLimiter::clear($key);

        $codes = TwoFactor::newRecoveryCodes();
        $me->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => $codes])->save();
        app(ActivityLogger::class)->info("Two-factor turned on by \"{$me->username}\"", 'auth');

        return $this->done('Two-factor authentication is on. Save your recovery codes.')->with('recovery_codes', $codes);
    }

    /** Wrong-code counter for the Profile 2FA setup box: one per user. */
    private static function setupKey(User $user): string
    {
        return '2fa-setup:'.$user->id;
    }

    /**
     * Super admin: set the IPs / ranges the own account may sign in from. Needs the login password, and refuses a
     * list that does not cover the current IP (that would lock the super admin out at the next click).
     */
    public function saveAllowedIps(Request $request)
    {
        $me = $this->confirmPassword($request);
        abort_unless($me->isSuperAdmin(), 403);
        abort_unless(\Modules\Settings\Models\AppSetting::ruleOn('allow_ip_restriction') || $me->hasIpRestriction(), 403, 'Sign-in IP restriction is turned off for this company.');

        $list = IpWhitelist::parse($request->input('allowed_ips'));
        if (count($list) > IpWhitelist::MAX_ENTRIES) {
            throw ValidationException::withMessages(['allowed_ips' => 'Use at most '.IpWhitelist::MAX_ENTRIES.' entries.']);
        }
        if ($bad = IpWhitelist::invalid($list)) {
            throw ValidationException::withMessages(['allowed_ips' => 'Not a valid IP address or range: '.implode(', ', array_slice($bad, 0, 3)).'.']);
        }
        $ip = $request->ip();
        if ($list !== [] && ! IpWhitelist::matches($ip, $list)) {
            throw ValidationException::withMessages(['allowed_ips' => "Your current IP ({$ip}) is not in the list. Saving it would lock you out. Add it first."]);
        }

        $me->forceFill(['allowed_ips' => $list === [] ? null : $list])->save();
        app(ActivityLogger::class)->warning("Sign-in IP whitelist of \"{$me->username}\" ".($list === [] ? 'cleared' : 'set to '.count($list).' entr'.(count($list) === 1 ? 'y' : 'ies')).' (own account)', 'auth');

        return $this->done($list === [] ? 'IP whitelist cleared. You can sign in from anywhere.' : 'IP whitelist saved.');
    }

    public function twoFactorCancel()
    {
        $me = Auth::user();
        if (! $me->hasTwoFactor()) {
            $me->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        }

        return back();
    }

    public function twoFactorDisable(Request $request)
    {
        $me = $this->confirmPassword($request);
        if (! $me->hasTwoFactor()) {
            return back();
        }
        if ($me->twoFactorRequired()) {
            throw ValidationException::withMessages(['code' => 'Your company requires two-factor, so it cannot be turned off.']);
        }
        if (! TwoFactor::check($me, (string) $request->input('code'))) {
            throw ValidationException::withMessages(['code' => 'Enter a current authenticator code or an unused recovery code.']);
        }

        $me->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        app(ActivityLogger::class)->warning("Two-factor turned off by \"{$me->username}\"", 'auth');

        return $this->done('Two-factor authentication is off.');
    }

    public function twoFactorRecovery(Request $request)
    {
        $me = $this->confirmPassword($request);
        if (! $me->hasTwoFactor()) {
            return back();
        }

        $codes = TwoFactor::newRecoveryCodes();
        $me->forceFill(['two_factor_recovery_codes' => $codes])->save();

        return $this->done('New recovery codes created. The old ones no longer work.')->with('recovery_codes', $codes);
    }

    // ---------------------------------------------------------------- delete account

    public function destroy(Request $request)
    {
        $me = $this->confirmPassword($request);
        if ($me->isSystemUser()) {
            return back()->withErrors(['password' => 'This account cannot be deleted from here.']);
        }

        app(ActivityLogger::class)->warning("User \"{$me->username}\" deleted their own account", 'user');
        Avatar::delete($me->avatar);
        Auth::logout();
        $me->delete();
        Session::invalidate();
        Session::regenerateToken();

        return redirect('/login');
    }

    // ---------------------------------------------------------------- new sign-in alerts

    public function loginAlertConfirm(Request $request)
    {
        $request->validate(['id' => ['required', 'integer']]);
        \App\Support\LoginDevices::confirm($request, Auth::user(), (int) $request->input('id'));

        return back()->with('flash_message', 'Thanks, noted.')->with('flash_type', 'success');
    }

    /** "Not me": other sessions end and the user is taken to the Password tab. */
    public function loginAlertDeny(Request $request)
    {
        $request->validate(['id' => ['required', 'integer']]);
        if (! \App\Support\LoginDevices::deny($request, Auth::user(), (int) $request->input('id'))) {
            return back();
        }

        return redirect('/profile#password')->with('flash_message', 'The other sessions were signed out. Change your password now.')->with('flash_type', 'warning');
    }

    /** "Sign out all other devices" (asks the login password). */
    public function signOutOthers(Request $request)
    {
        $me = $this->confirmPassword($request);
        \App\Support\LoginDevices::endOtherSessions($request, $me);

        return $this->done('All other devices were signed out.');
    }

    // ---------------------------------------------------------------- helpers

    /** Requires the login password in the request; throws a validation error on the "password" field when wrong. */
    private function confirmPassword(Request $request): User
    {
        $request->validate(['password' => ['required', 'string']]);
        $me = Auth::user();
        if (! Hash::check((string) $request->input('password'), (string) $me->password)) {
            throw ValidationException::withMessages(['password' => 'Incorrect password.']);
        }

        return $me;
    }

    private function done(string $message)
    {
        return redirect('/profile')->with('flash_message', $message)->with('flash_type', 'success');
    }
}
