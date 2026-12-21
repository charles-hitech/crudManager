<?php

namespace Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Inertia\Inertia;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Services\ActivityLogger;

/**
 * Company-wise role management. A role is a named bundle of per-menu access
 * levels (none / read / write) stored in menu_role_permissions. Roles with
 * company_id NULL are global built-in (system) roles: every company sees them,
 * but only the system user (super role) may change them. Custom roles belong to
 * one company and can be managed by anyone with the "roles" write permission.
 * Role names are unique per company. Roles flagged is_super bypass every check.
 */
class RoleController extends Controller
{
    public function index()
    {
        $companyId = $this->companyId();
        $roles = Role::visibleToCompany($companyId)->orderByDesc('is_super')->orderBy('name')->get();
        $perms = DB::table('menu_role_permissions')->get()->groupBy('role');
        $trashed = Role::onlyTrashed()->where('company_id', $companyId)->orderBy('name')->get(['id', 'name', 'slug', 'description', 'deleted_at', 'deleted_by']);
        $deleterNames = User::withTrashed()->whereIn('id', $trashed->pluck('deleted_by')->filter()->unique())->pluck('name', 'id');

        // Users counted within the current company only.
        $counts = DB::table('users')->whereNull('deleted_at')
            ->whereIn('id', DB::table('company_user')->where('company_id', $companyId)->select('user_id'))
            ->selectRaw('role, COUNT(*) as c')->groupBy('role')->pluck('c', 'role');

        $company = app(CurrentCompany::class)->current();

        return Inertia::render('UserManagement::Roles/Index', [
            'pageTitle' => 'Roles',
            'canWrite' => Gate::allows('menu-write', 'roles'),
            'companyName' => $company?->name,
            'sections' => $this->menuSections(),
            'deletedRoles' => $trashed->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'description' => $r->description, 'deleted_at' => $r->deleted_at?->format('d M Y H:i'), 'deleted_by_name' => $deleterNames[$r->deleted_by] ?? null])->values(),
            'roles' => $roles->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'slug' => $r->slug,
                'description' => $r->description,
                'is_system' => $r->is_system,
                'is_super' => $r->is_super,
                'is_active' => $r->is_active,
                'is_global' => $r->isGlobal(),
                'can_edit' => $this->canModify($r),
                'users_count' => (int) ($counts[$r->slug] ?? 0),
                'is_mine' => $r->slug === Auth::user()->role,
                'permissions' => (object) ($perms[$r->slug] ?? collect())->pluck('access_level', 'menu_key')->all(),
            ])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $companyId = $this->companyId();
        if (! $companyId) {
            return redirect('/roles')->with('flash_message', 'No company selected.')->with('flash_type', 'danger');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', $this->uniqueName($companyId)],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'permissions' => ['array'],
        ], ['name.unique' => 'A role with this name already exists (it may be under "Show deleted" - restore it instead).']);

        $companySlug = (string) app(CurrentCompany::class)->current()?->slug;
        $base = Str::slug($companySlug.' '.$data['name'], '_') ?: 'role';
        $slug = $base;
        for ($i = 2; Role::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'_'.$i;
        }

        DB::transaction(function () use ($data, $slug, $request, $companyId) {
            Role::create([
                'company_id' => $companyId,
                'name' => $data['name'],
                'slug' => $slug,
                'description' => $data['description'] ?? null,
                'is_active' => $request->boolean('is_active', true),
                'is_system' => false,
                'is_super' => false,
            ]);
            $this->syncPermissions($slug, $data['permissions'] ?? []);
        });

        \App\Support\OpsAlerts::accessChanged("Role \"{$data['name']}\" created", (string) Auth::user()->username, 'role');
        app(ActivityLogger::class)->info("Role \"{$data['name']}\" created", 'role', ['slug' => $slug, 'by' => Auth::user()->username]);

        return redirect('/roles')->with('flash_message', 'Role created successfully.')->with('flash_type', 'success');
    }

    public function update(Request $request)
    {
        $role = Role::find((int) $request->input('id'));

        if (! $role) {
            return redirect('/roles')->with('flash_message', 'Role not found.')->with('flash_type', 'danger');
        }
        if (! $this->canModify($role)) {
            abort(403, 'Built-in roles can only be changed by the system user.');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', $this->uniqueName($role->company_id ?? $this->companyId())->ignore($role->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'permissions' => ['array'],
        ]);

        $isMine = $role->slug === Auth::user()->role;
        $oldName = $role->name;

        // A role that still has users cannot be switched off (they would be locked out); move them to another role first.
        if (! $role->is_super && ! $isMine && $role->is_active && ! $request->boolean('is_active') && ($n = $role->users()->count()) > 0) {
            return redirect('/roles')->with('flash_message', 'Reassign the '.$n.' user(s) on this role before making it inactive.')->with('flash_type', 'danger');
        }

        DB::transaction(function () use ($role, $data, $request, $isMine) {
            $role->name = $data['name'];
            $role->description = $data['description'] ?? null;
            // Never deactivate a super role or the role you are currently signed in with.
            if (! $role->is_super && ! $isMine) {
                $role->is_active = $request->boolean('is_active');
            }
            $role->save();

            // Super roles bypass checks, so their stored permissions are irrelevant.
            if (! $role->is_super) {
                $this->syncPermissions($role->slug, $data['permissions'] ?? []);
            }
        });

        \App\Support\OpsAlerts::accessChanged("Role \"{$oldName}\" updated", (string) Auth::user()->username, 'role');
        app(ActivityLogger::class)->info("Role \"{$oldName}\" updated", 'role', ['slug' => $role->slug, 'by' => Auth::user()->username]);

        return redirect('/roles')->with('flash_message', 'Role updated successfully.')->with('flash_type', 'success');
    }

    /** Switch a role Active / Inactive from the list. Inactive roles are not offered when creating or editing users. */
    public function toggle(Request $request)
    {
        $role = Role::find((int) $request->input('id'));
        if (! $role) {
            return redirect('/roles')->with('flash_message', 'Role not found.')->with('flash_type', 'danger');
        }
        if (! $this->canModify($role)) {
            abort(403, 'Built-in roles can only be changed by the system user.');
        }
        if ($role->is_super || $role->slug === Auth::user()->role) {
            return redirect('/roles')->with('flash_message', 'This role cannot be made inactive (full-access role, or the role you are signed in with).')->with('flash_type', 'danger');
        }

        if ($role->is_active && ($n = $role->users()->count()) > 0) {
            return redirect('/roles')->with('flash_message', 'Reassign the '.$n.' user(s) on "'.$role->name.'" before making it inactive.')->with('flash_type', 'danger');
        }

        $role->is_active = ! $role->is_active;
        $role->save();
        $state = $role->is_active ? 'activated' : 'deactivated';
        \App\Support\OpsAlerts::accessChanged("Role \"{$role->name}\" {$state}", (string) Auth::user()->username, 'role');
        app(ActivityLogger::class)->info("Role \"{$role->name}\" {$state}", 'role', ['slug' => $role->slug, 'by' => Auth::user()->username]);

        return redirect('/roles')->with('flash_message', 'Role "'.$role->name.'" is now '.($role->is_active ? 'active' : 'inactive').'.')->with('flash_type', 'success');
    }

    public function destroy(Request $request)
    {
        $role = Role::find((int) $request->input('id'));

        if (! $role) {
            return redirect('/roles')->with('flash_message', 'Role not found.')->with('flash_type', 'danger');
        }

        if ($role->is_system) {
            return redirect('/roles')->with('flash_message', 'Built-in roles cannot be deleted.')->with('flash_type', 'danger');
        }
        if (! $this->canModify($role)) {
            abort(403);
        }

        $usersCount = $role->users()->count(); // soft-deleted users are not counted
        if ($usersCount > 0) {
            return redirect('/roles')->with('flash_message', 'Reassign the '.$usersCount.' user(s) on this role before deleting it.')->with('flash_type', 'danger');
        }

        DB::transaction(function () use ($role) {
            // Permissions are kept so the role can be restored; the slug stays reserved.
            $role->delete();
        });

        \App\Support\OpsAlerts::accessChanged("Role \"{$role->name}\" deleted", (string) Auth::user()->username, 'role');
        app(ActivityLogger::class)->info("Role \"{$role->name}\" deleted", 'role', ['slug' => $role->slug, 'by' => Auth::user()->username]);

        return redirect('/roles')->with('flash_message', 'Role deleted. It can be restored from "Show deleted".')->with('flash_type', 'success');
    }

    public function restore(Request $request)
    {
        $role = Role::onlyTrashed()->find((int) $request->input('id'));

        if (! $role || ! $this->canModify($role)) {
            return redirect('/roles')->with('flash_message', 'Deleted role not found.')->with('flash_type', 'danger');
        }
        if (Role::where('company_id', $role->company_id)->where('name', $role->name)->exists()) {
            return redirect('/roles')->with('flash_message', 'A role named "'.$role->name.'" already exists. Rename it before restoring.')->with('flash_type', 'danger');
        }

        $role->restore();
        \App\Support\OpsAlerts::accessChanged("Role \"{$role->name}\" restored", (string) Auth::user()->username, 'role');
        app(ActivityLogger::class)->info("Role \"{$role->name}\" restored", 'role', ['slug' => $role->slug, 'by' => Auth::user()->username]);

        return redirect('/roles')->with('flash_message', 'Role restored.')->with('flash_type', 'success');
    }

    /**
     * Live "is this role name free?" check for the role form. Same rule as store/update: names are unique
     * within the company (deleted roles count, they can be restored) and cannot reuse a built-in role name.
     */
    public function checkName(Request $request)
    {
        $name = trim((string) $request->query('name', ''));
        $role = $request->filled('id') ? Role::withTrashed()->find((int) $request->query('id')) : null;
        $companyId = (int) ($role?->company_id ?? $this->companyId());
        if ($name === '') {
            return response()->json(['taken' => false, 'message' => null]);
        }

        $same = fn ($q) => $q->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->when($role, fn ($w) => $w->where('id', '!=', $role->id));
        $mine = $same(Role::withTrashed()->where('company_id', $companyId))->first();
        if ($mine) {
            $company = (string) app(CurrentCompany::class)->current()?->name;

            return response()->json(['taken' => true, 'message' => $mine->trashed()
                ? 'A deleted role with this name exists in this company. Restore it from "Show deleted" or pick another name.'
                : 'A role named "'.$mine->name.'" already exists in '.($company ?: 'this company').'.']);
        }
        if ($same(Role::withTrashed()->whereNull('company_id')->where('is_system_user', true))->exists()) {
            return response()->json(['taken' => true, 'message' => 'This name is reserved for a built-in role.']);
        }

        return response()->json(['taken' => false, 'message' => null]);
    }

    private function companyId(): int
    {
        return app(CurrentCompany::class)->id();
    }

    /**
     * Global (system) roles are changeable only by the system user (super role);
     * company roles only inside their own company.
     */
    private function canModify(Role $role): bool
    {
        if ($role->isGlobal()) {
            return (bool) Auth::user()?->isSuperAdmin();
        }

        return (int) $role->company_id === $this->companyId();
    }

    /** Name must be unique within the company and must not reuse a built-in role name. */
    private function uniqueName(int $companyId): Unique
    {
        return Rule::unique('roles', 'name')->where(
            fn ($q) => $q->where(fn ($w) => $w->where('company_id', $companyId)
                ->orWhere(fn ($g) => $g->whereNull('company_id')->where('is_system_user', true)))
        );
    }

    /** @param array<string,string> $permissions menu_key => none|read|write */
    private function syncPermissions(string $slug, array $permissions): void
    {
        // Only menus the current company has can be granted; rows for other menus are left untouched
        // (matters for global roles that other companies also use).
        $validKeys = app(CurrentCompany::class)->menuKeys();

        DB::table('menu_role_permissions')->where('role', $slug)->whereIn('menu_key', $validKeys)->delete();

        $rows = [];
        foreach ($permissions as $key => $level) {
            if (in_array($key, $validKeys, true) && in_array($level, ['read', 'write'], true)) {
                $rows[] = ['menu_key' => $key, 'role' => $slug, 'access_level' => $level];
            }
        }
        if ($rows) {
            DB::table('menu_role_permissions')->insert($rows);
        }
    }

    private function menuSections(): array
    {
        $allowed = app(CurrentCompany::class)->menuKeys();
        $sections = [];
        foreach (DB::table('menu_items')->whereIn('menu_key', $allowed)->orderBy('sort_order')->get() as $item) {
            $sections[$item->section][] = ['menu_key' => $item->menu_key, 'label' => $item->label, 'icon' => $item->icon];
        }

        return collect($sections)->map(fn ($items, $name) => ['name' => (string) $name, 'items' => $items])->values()->all();
    }
}
