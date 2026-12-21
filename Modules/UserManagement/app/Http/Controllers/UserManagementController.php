<?php

namespace Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\Avatar;
use App\Support\IpWhitelist;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Modules\Company\Models\Company;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Services\ActivityLogger;

/**
 * User CRUD. Access is controlled by the dynamic "users" menu permission
 * (read to list, write to create/toggle/delete/edit others). Any signed-in
 * user may edit their own profile but never their own role or active flag.
 * Only super roles may manage other super users or assign super roles.
 */
class UserManagementController extends Controller
{
    public function index()
    {
        $me = Auth::user();
        // Strictly the users assigned to the company currently being worked in.
        $users = User::with(['createdBy', 'updatedBy', 'roleModel', 'companies:companies.id,companies.name'])
            ->whereIn('users.id', $this->companyUserIds())
            // Users on a system-user role (Super Admin, Developer) are only listed to system users.
            ->when(! $me->isSystemUser(), fn ($q) => $q->whereNotIn('users.role', Role::where('is_system_user', true)->select('slug')))
            ->orderBy('name')->get();
        $canWrite = Gate::allows('menu-write', 'users');
        $deleted = User::onlyTrashed()
            ->whereIn('users.id', $this->companyUserIds())
            ->when(! $me->isSystemUser(), fn ($q) => $q->whereNotIn('users.role', Role::where('is_system_user', true)->select('slug')))
            ->orderBy('name')->get();

        $deleterNames = User::withTrashed()->whereIn('id', $deleted->pluck('deleted_by')->filter()->unique())->pluck('name', 'id');

        return Inertia::render('UserManagement::Index', [
            'deletedUsers' => $canWrite ? $deleted->filter(fn ($u) => $me->canManageUser($u))->map(fn ($u) => [
                'id' => $u->id, 'name' => $u->name, 'username' => $u->username, 'email' => $u->email,
                'deleted_at' => $u->deleted_at?->format('d M Y h:i A'),
                'deleted_by_name' => $deleterNames[$u->deleted_by] ?? null,
            ])->values()->all() : [],
            // Follows the name set in Menu Manager so renaming the "Users" menu renames this page too.
            'pageTitle' => DB::table('menu_items')->where('menu_key', 'users')->value('label') ?: 'User Management',
            'canWrite' => $canWrite,
            'roles' => $me->assignableRoles(),
            'companies' => $this->companyOptions(),
            'currentCompanyId' => app(CurrentCompany::class)->id(),
            // Sign-in IP whitelist: only super admins see and edit it.
            'canSetIps' => $me->isSuperAdmin(),
            'myIp' => $me->isSuperAdmin() ? request()->ip() : null,
            'users' => $users->map(fn ($u) => [
                'id' => $u->id,
                'allowed_ips' => $me->isSuperAdmin() ? $u->allowedIpList() : [],
                'ip_count' => $me->isSuperAdmin() ? count($u->allowedIpList()) : 0,
                'can_use_master_pin' => $me->isSuperAdmin() && (bool) $u->can_use_master_pin,
                'two_factor_policy' => $u->two_factor_policy ?: 'default',
                'company_ids' => $me->isSuperAdmin() ? $u->companies->pluck('id')->values()->all() : [],
                'name' => $u->name,
                'username' => $u->username,
                'email' => $u->email,
                'avatar_url' => $u->avatar_url,
                'role' => $u->role,
                'role_name' => $u->roleLabel(),
                'role_is_super' => (bool) $u->roleModel?->is_super,
                'is_active' => (bool) $u->is_active,
                'last_login_at' => $u->last_login_at ? $u->last_login_at->format('d M Y h:i A') : null,
                'last_login_ts' => $u->last_login_at?->timestamp,
                'created_at' => $u->created_at ? $u->created_at->format('d M Y h:i A') : null,
                'created_by_name' => $u->createdBy?->name,
                // Only shown when it differs from creation (never edited = no "updated" line).
                'updated_at' => $u->updated_at && $u->updated_at->ne($u->created_at) ? $u->updated_at->format('d M Y h:i A') : null,
                'updated_by_name' => $u->updatedBy?->name,
                'company_names' => $me->isSuperAdmin() ? $u->companies->pluck('name')->sort()->values()->all() : [],
                'is_me' => $u->id === $me->id,
                'can_manage' => $canWrite && $me->canManageUser($u),
                'can_edit' => ($canWrite && $me->canManageUser($u)) || $u->id === $me->id,
            ])->values()->all(),
        ]);
    }

    /**
     * "Allow master password" in the user form: super admins only, never on yourself. Turning it off also wipes the user's PIN
     * (allowing it again means setting a fresh one) and is written to the activity log.
     */
    private function applyMasterPinPermission(Request $request, User $user): void
    {
        $me = Auth::user();
        if (! $me->isSuperAdmin() || ! $request->exists('can_use_master_pin') || $user->id === $me->id || ! \Modules\Settings\Models\AppSetting::ruleOn('allow_master_pin')) {
            return;
        }
        $allow = $request->boolean('can_use_master_pin');
        if ($allow === (bool) $user->can_use_master_pin) {
            return;
        }
        $user->can_use_master_pin = $allow;
        if (! $allow && $user->master_password !== null) {
            $user->forceFill(['master_password' => null]);
        }
        app(\Modules\Core\Services\ActivityLogger::class)->info('Master password '.($allow ? 'allowed' : 'turned off (PIN cleared)')." for \"{$user->username}\" by \"{$me->username}\"", 'auth');
    }

    /** "Two-factor" select in the user form: super admins only, never on yourself. "off" also wipes the user's 2FA. */
    private function applyTwoFactorPolicy(Request $request, User $user): void
    {
        $me = Auth::user();
        $policy = $request->input('two_factor_policy');
        if (! $me->isSuperAdmin() || ! in_array($policy, User::TWO_FACTOR_POLICIES, true) || $user->id === $me->id || ! \Modules\Settings\Models\AppSetting::ruleOn('allow_two_factor')) {
            return;
        }
        if ($policy === ($user->two_factor_policy ?: 'default')) {
            return;
        }
        $user->two_factor_policy = $policy;
        if ($policy === 'off' && $user->two_factor_secret !== null) {
            $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null]);
        }
        app(\Modules\Core\Services\ActivityLogger::class)->info("Two-factor policy set to '{$policy}' for \"{$user->username}\" by \"{$me->username}\"", 'auth');
    }

    /**
     * The sign-in IP whitelist typed in the user form. Only super admins may set it; for anyone else (or when the
     * field is not sent) the list is left alone: ['list' => null]. A typed list that is empty clears it: ['list' => []].
     *
     * @return array{list: ?list<string>, error: ?\Illuminate\Http\RedirectResponse}
     */
    private function ipListFromRequest(Request $request): array
    {
        if (! Auth::user()->isSuperAdmin() || ! $request->exists('allowed_ips') || ! \Modules\Settings\Models\AppSetting::ruleOn('allow_ip_restriction')) {
            return ['list' => null, 'error' => null];
        }

        $list = IpWhitelist::parse((string) $request->input('allowed_ips'));
        if (count($list) > IpWhitelist::MAX_ENTRIES) {
            return ['list' => null, 'error' => back()->withErrors(['allowed_ips' => 'Use at most '.IpWhitelist::MAX_ENTRIES.' entries.'])];
        }
        if ($bad = IpWhitelist::invalid($list)) {
            return ['list' => null, 'error' => back()->withErrors(['allowed_ips' => 'Not a valid IP address or range: '.implode(', ', array_slice($bad, 0, 3)).'.'])];
        }

        return ['list' => $list, 'error' => null];
    }

    /** Subquery of user ids that belong to the current company. */
    private function companyUserIds()
    {
        return DB::table('company_user')
            ->where('company_id', app(CurrentCompany::class)->id())
            ->select('user_id');
    }

    /** Companies a developer can be assigned to (super admin only; empty for everyone else). */
    private function companyOptions(): array
    {
        if (! Auth::user()->isSuperAdmin()) {
            return [];
        }

        return Company::where('is_active', true)->orderBy('name')->get(['id', 'name'])->all();
    }

    /**
     * Company ids picked for a developer. Null = not applicable (not a super admin, or not a developer);
     * an empty array means none were picked (callers reject that).
     */
    private function developerCompanyIds(Request $request, string $role): ?array
    {
        if (! Auth::user()->isSuperAdmin() || $role !== User::ROLE_DEVELOPER) {
            return null;
        }

        return array_values(array_unique(array_map('intval', (array) $request->input('company_ids', []))));
    }

    private function inCompany(User $u): bool
    {
        return $u->id === Auth::id() || $this->companyUserIds()->where('user_id', $u->id)->exists();
    }

    /** Replace / remove the picture on $user from the request (does not save the model). */
    private function applyAvatar(Request $request, User $user): void
    {
        if ($request->hasFile('avatar')) {
            $new = Avatar::store($request->file('avatar'));
            Avatar::delete($user->avatar);
            $user->avatar = $new;
        } elseif ($request->boolean('remove_avatar')) {
            Avatar::delete($user->avatar);
            $user->avatar = null;
        }
    }

    public function edit(Request $request)
    {
        $editId = (int) $request->query('id');
        $editing = User::with('roleModel')->find($editId);

        if (! $editing || ! $this->inCompany($editing)) {
            return redirect('/users')->with('flash_message', 'User not found.')->with('flash_type', 'danger');
        }

        $me = Auth::user();
        $isMe = $editId === $me->id;
        if ($isMe) {
            return redirect('/profile');
        }
        $canManage = Gate::allows('menu-write', 'users') && $me->canManageUser($editing);

        if (! $isMe && ! $canManage) {
            abort(403);
        }

        $roles = $me->assignableRoles();
        if (! $roles->contains('slug', $editing->role) && $editing->roleModel) {
            $roles->push($editing->roleModel);
        }

        return Inertia::render('UserManagement::Form', [
            'pageTitle' => 'Edit User',
            'editing' => [
                'id' => $editing->id,
                'name' => $editing->name,
                'username' => $editing->username,
                'email' => $editing->email,
                'avatar_url' => $editing->avatar_url,
                'role' => $editing->role,
                'is_active' => (bool) $editing->is_active,
                'company_ids' => $me->isSuperAdmin() ? $editing->companies()->pluck('companies.id')->all() : [],
                'allowed_ips' => $me->isSuperAdmin() ? $editing->allowedIpList() : [],
                'can_use_master_pin' => $me->isSuperAdmin() && (bool) $editing->can_use_master_pin,
                'two_factor_policy' => $editing->two_factor_policy ?: 'default',
            ],
            'canSetIps' => $me->isSuperAdmin(),
            'myIp' => $me->isSuperAdmin() ? request()->ip() : null,
            'companies' => $this->companyOptions(),
            'canChangeRole' => $canManage && ! $isMe,
            'roles' => $roles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'slug' => $r->slug])->values(),
        ]);
    }

    /** Live uniqueness check used by the add/edit user form. */
    public function checkUnique(Request $request)
    {
        $field = $request->query('field');
        $value = trim((string) $request->query('value'));

        if (! in_array($field, ['username', 'email'], true) || $value === '') {
            return response()->json(['available' => true]);
        }

        // Trashed users still hold their username/email (unique index), so they count as taken.
        $row = User::withTrashed()->where($field, mb_strtolower($value))
            ->when($request->query('ignore_id'), fn ($q, $id) => $q->where('id', '!=', (int) $id))
            ->first(['id', 'deleted_at']);

        return response()->json(['available' => ! $row, 'deleted' => (bool) $row?->deleted_at]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'username' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('users', 'username')],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'allowed_ips' => ['nullable', 'string', 'max:5000'],
            'can_use_master_pin' => ['nullable', 'boolean'],
            'two_factor_policy' => ['nullable', Rule::in(User::TWO_FACTOR_POLICIES)],
            'role' => ['required', Rule::exists('roles', 'slug')],
            'is_active' => ['boolean'],
            'avatar' => Avatar::rules(),
            'company_ids' => ['nullable', 'array'],
            'company_ids.*' => ['integer', Rule::exists('companies', 'id')],
        ], [
            'username.unique' => 'This username is already taken (a deleted user may hold it - restore that user instead).',
            'email.unique' => 'This email is already in use (a deleted user may hold it - restore that user instead).',
        ]);

        if (! Auth::user()->assignableRoles()->contains('slug', $data['role'])) {
            return back()->with('flash_message', 'You cannot assign that role.')->with('flash_type', 'danger');
        }

        $devCompanyIds = $this->developerCompanyIds($request, $data['role']);
        if ($devCompanyIds !== null && $devCompanyIds === []) {
            return back()->withErrors(['company_ids' => 'Select at least one company for the developer.'])->withInput();
        }

        ['list' => $ips, 'error' => $ipError] = $this->ipListFromRequest($request);
        if ($ipError) {
            return $ipError->withInput();
        }

        $user = new User(Arr::except($data, ['avatar', 'company_ids', 'allowed_ips', 'can_use_master_pin', 'two_factor_policy']) + ['created_by' => Auth::id()]);
        if (Auth::user()->isSuperAdmin()) { // only a super admin may allow the master password
            if (\Modules\Settings\Models\AppSetting::ruleOn('allow_master_pin')) {
                $user->can_use_master_pin = $request->boolean('can_use_master_pin');
            }
            if (\Modules\Settings\Models\AppSetting::ruleOn('allow_two_factor') && in_array($request->input('two_factor_policy'), User::TWO_FACTOR_POLICIES, true)) {
                $user->two_factor_policy = $request->input('two_factor_policy');
            }
        }
        if ($ips !== null) {
            $user->allowed_ips = $ips === [] ? null : $ips;
        }
        try {
            $this->applyAvatar($request, $user);
        } catch (\Throwable $e) {
            return back()->withErrors(['avatar' => $e->getMessage()])->withInput();
        }
        // New users start in the creator's current company (super admin can reassign on the Companies page).
        $company = app(CurrentCompany::class)->current();
        if ($devCompanyIds) {
            // Developer: exactly the companies picked in the form.
            $user->current_company_id = $devCompanyIds[0];
        } elseif ($company) {
            $user->current_company_id = $company->id;
        }
        $user->save();

        if ($devCompanyIds) {
            $user->companies()->sync($devCompanyIds);
        } elseif ($company) {
            $user->companies()->syncWithoutDetaching([$company->id]);
        }

        \App\Support\OpsAlerts::accessChanged("User \"{$user->username}\" created", (string) Auth::user()->username);
        app(ActivityLogger::class)->info("User \"{$user->username}\" created", 'user', ['role' => $user->role, 'by' => Auth::user()->username]);

        return redirect('/users')->with('flash_message', 'User created successfully.')->with('flash_type', 'success');
    }

    public function update(Request $request)
    {
        $existing = User::with('roleModel')->find((int) $request->input('id'));

        if (! $existing || ! $this->inCompany($existing)) {
            return redirect('/users')->with('flash_message', 'User not found.')->with('flash_type', 'danger');
        }

        $me = Auth::user();
        $isMe = $existing->id === $me->id;
        if ($isMe) {
            return redirect('/profile')->with('flash_message', 'Use My Profile to change your password.')->with('flash_type', 'warning');
        }
        $canManage = Gate::allows('menu-write', 'users') && $me->canManageUser($existing);

        if (! $isMe && ! $canManage) {
            abort(403);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'username' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('users', 'username')->ignore($existing->id)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($existing->id)],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
            'allowed_ips' => ['nullable', 'string', 'max:5000'],
            'can_use_master_pin' => ['nullable', 'boolean'],
            'two_factor_policy' => ['nullable', Rule::in(User::TWO_FACTOR_POLICIES)],
            'role' => ['nullable', Rule::exists('roles', 'slug')],
            'is_active' => ['boolean'],
            'avatar' => Avatar::rules(),
            'remove_avatar' => ['boolean'],
            'company_ids' => ['nullable', 'array'],
            'company_ids.*' => ['integer', Rule::exists('companies', 'id')],
        ], [
            'username.unique' => 'This username is already taken (a deleted user may hold it - restore that user instead).',
            'email.unique' => 'This email is already in use (a deleted user may hold it - restore that user instead).',
        ]);

        $existing->fill(collect($data)->only(['name', 'username', 'email'])->all());

        // Sign-in IP whitelist: super admin only, never on yourself (your own is set in My Profile, with a lock-out check).
        ['list' => $ips, 'error' => $ipError] = $this->ipListFromRequest($request);
        if ($ipError) {
            return $ipError;
        }

        // Role / active flag can only be changed by someone managing the user, never on yourself.
        if ($canManage && ! $isMe) {
            if ($ips !== null) {
                $existing->allowed_ips = $ips === [] ? null : $ips;
            }
            $role = $data['role'] ?? $existing->role;
            if ($role !== $existing->role && ! $me->assignableRoles()->contains('slug', $role)) {
                return back()->with('flash_message', 'You cannot assign that role.')->with('flash_type', 'danger');
            }
            $existing->role = $role;
            $existing->is_active = $request->boolean('is_active');
            $this->applyMasterPinPermission($request, $existing);
            $this->applyTwoFactorPolicy($request, $existing);

            $devCompanyIds = $this->developerCompanyIds($request, $role);
            if ($devCompanyIds !== null) {
                if ($devCompanyIds === []) {
                    return back()->withErrors(['company_ids' => 'Select at least one company for the developer.']);
                }
                if (! in_array((int) $existing->current_company_id, $devCompanyIds, true)) {
                    $existing->current_company_id = $devCompanyIds[0];
                }
            }
        }

        if (! empty($data['password'])) {
            $existing->password = $data['password'];
        }

        try {
            $this->applyAvatar($request, $existing);
        } catch (\Throwable $e) {
            return back()->withErrors(['avatar' => $e->getMessage()]);
        }

        $existing->save();

        if (isset($devCompanyIds) && $devCompanyIds) {
            $existing->companies()->sync($devCompanyIds);
        }

        \App\Support\OpsAlerts::accessChanged("User \"{$existing->username}\" updated", (string) Auth::user()->username);
        app(ActivityLogger::class)->info("User \"{$existing->username}\" updated", 'user', ['role' => $existing->role, 'by' => Auth::user()->username]);

        return redirect($canManage ? '/users' : '/')->with('flash_message', 'User updated successfully.')->with('flash_type', 'success');
    }

    public function toggle(Request $request)
    {
        $existing = User::with('roleModel')->find((int) $request->input('id'));

        if (! $existing || ! $this->inCompany($existing) || $existing->id === Auth::id() || ! Auth::user()->canManageUser($existing)) {
            return redirect('/users')->with('flash_message', 'Cannot change status for that user.')->with('flash_type', 'danger');
        }

        $existing->update(['is_active' => ! $existing->is_active]);

        \App\Support\OpsAlerts::accessChanged("User \"{$existing->username}\" ".($existing->is_active ? 'activated' : 'deactivated'), (string) Auth::user()->username);
        app(ActivityLogger::class)->info("User \"{$existing->username}\" ".($existing->is_active ? 'activated' : 'deactivated'), 'user', ['by' => Auth::user()->username]);

        return redirect('/users')->with('flash_message', 'User status updated.')->with('flash_type', 'success');
    }

    public function destroy(Request $request)
    {
        $existing = User::with('roleModel')->find((int) $request->input('id'));

        if ($existing && $existing->id === Auth::id()) {
            return redirect('/users')->with('flash_message', 'You cannot delete your own account.')->with('flash_type', 'danger');
        }

        if (! $existing || ! $this->inCompany($existing) || ! Auth::user()->canManageUser($existing)) {
            return redirect('/users')->with('flash_message', 'Cannot delete that user.')->with('flash_type', 'danger');
        }

        // Soft delete: the avatar file is kept so the user can be restored.
        $existing->delete();

        \App\Support\OpsAlerts::accessChanged("User \"{$existing->username}\" deleted", (string) Auth::user()->username);
        app(ActivityLogger::class)->info("User \"{$existing->username}\" deleted", 'user', ['by' => Auth::user()->username]);

        return redirect('/users')->with('flash_message', 'User deleted. They can be restored from "Show deleted".')->with('flash_type', 'success');
    }

    public function restore(Request $request)
    {
        $existing = User::onlyTrashed()->with('roleModel')->find((int) $request->input('id'));

        if (! $existing || ! $this->inCompany($existing) || ! Auth::user()->canManageUser($existing)) {
            return redirect('/users')->with('flash_message', 'Cannot restore that user.')->with('flash_type', 'danger');
        }

        $existing->restore();

        \App\Support\OpsAlerts::accessChanged("User \"{$existing->username}\" restored", (string) Auth::user()->username);
        app(ActivityLogger::class)->info("User \"{$existing->username}\" restored", 'user', ['by' => Auth::user()->username]);

        return redirect('/users')->with('flash_message', 'User restored.')->with('flash_type', 'success');
    }
}
