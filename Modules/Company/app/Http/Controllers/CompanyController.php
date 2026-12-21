<?php

namespace Modules\Company\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Modules\Company\Models\Company;
use Modules\Company\Models\MaintenanceLog;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Tenancy\TenantManager;
use Modules\Core\Tenancy\TenantProvisioner;
use Modules\MenuManagement\Models\MenuItem;
use Modules\Settings\Models\AppSetting;

class CompanyController extends Controller
{
    /** Menus only the super admin gets; never offered for assignment. */
    private const SUPER_ONLY = ['companies', 'system-monitor', 'security', 'database-manage', 'settings-data-studio', 'settings-socket', 'settings-push', 'settings-ai', 'settings-batch', 'settings-conditions', 'login-security'];

    /** Accent keys, same as ACCENTS in resources/js/composables/useAppearance.js. */
    public const ACCENTS = ['blue', 'indigo', 'emerald', 'rose', 'amber', 'slate', 'sky', 'teal', 'lime', 'violet', 'fuchsia', 'pink', 'orange', 'brown'];

    public function index()
    {
        $menus = MenuItem::whereNotIn('menu_key', self::SUPER_ONLY)->orderBy('sort_order')->get(['menu_key', 'label', 'section']);
        $assigned = DB::table('company_menus')->get()->groupBy('company_id');
        $members = DB::table('company_user')->get()->groupBy('company_id');
        // Maintenance history (one row per event), newest first. A company's list also shows the "all companies" events (company_id NULL).
        $canDown = (bool) auth()->user()?->canManageMaintenance();
        $logs = $canDown ? MaintenanceLog::orderByDesc('id')->limit(400)->get() : collect();
        $logRow = fn (MaintenanceLog $l) => [
            'id' => $l->id, 'scope' => $l->company_id === null ? 'all' : 'company', 'event' => $l->event,
            'at' => $l->at?->toIso8601String(), 'by_name' => $l->by_name,
            'old_until' => $l->old_until?->toIso8601String(), 'new_until' => $l->new_until?->toIso8601String(),
            'old_message' => $l->old_message, 'new_message' => $l->new_message, 'duration_seconds' => $l->duration_seconds,
        ];
        $trashed = Company::onlyTrashed()->orderBy('name')->get(['id', 'name', 'deleted_at', 'deleted_by']);
        $deleterNames = User::withTrashed()->whereIn('id', $trashed->pluck('deleted_by')->filter()->unique())->pluck('name', 'id');
        $deleted = $trashed->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'deleted_at' => $c->deleted_at?->format('d M Y H:i'), 'deleted_by_name' => $deleterNames[$c->deleted_by] ?? null]);

        return Inertia::render('Company::Index', [
            'pageTitle' => 'Companies',
            'companies' => Company::orderBy('name')->get()->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'slug' => $c->slug, 'accent' => $c->accent ?: 'emerald', 'is_active' => $c->is_active,
                'db_name' => $c->db_name, 'db_ready' => (bool) $c->db_ready, 'tenancy_enabled' => (bool) $c->tenancy_enabled, 'db_status' => config('tenancy.visible') ? app(TenantProvisioner::class)->status($c) : null, 'db_moved' => (bool) $c->db_data_moved_at,
                'created_at' => $c->created_at?->toIso8601String(), 'db_created_at' => $c->db_created_at?->toIso8601String(), 'db_data_moved_at' => $c->db_data_moved_at?->toIso8601String(),
                // Only an active down state counts: an expired auto-up time means the company is already up again.
                'is_down' => $c->is_down && (! $c->down_until || $c->down_until->isFuture()),
                'down_message' => $c->down_message,
                'down_at' => $c->down_at?->toIso8601String(), 'down_until' => $c->down_until?->toIso8601String(),
                'menu_keys' => ($assigned[$c->id] ?? collect())->pluck('menu_key')->values(),
                'voice_agent' => AppSetting::companyValue($c->id, 'voice_agent_enabled') !== '0', // footer Voice agent, on unless switched off
                'socket' => AppSetting::companyValue($c->id, 'reverb_enabled') !== '0', // live updates over the socket, on unless switched off
                'user_ids' => ($members[$c->id] ?? collect())->pluck('user_id')->values(),
                'down_logs' => $logs->filter(fn ($l) => $l->company_id === null || (int) $l->company_id === (int) $c->id)->take(30)->map($logRow)->values(),
            ]),
            'deletedCompanies' => $deleted,
            'systemDown' => ($si = app(CurrentCompany::class)->systemInfo())
                ? ['down' => true, 'message' => $si['message'], 'since' => $si['since']?->toIso8601String(), 'until' => $si['until']?->toIso8601String()]
                : ['down' => false, 'message' => null, 'since' => null, 'until' => null],
            'canDown' => $canDown,
            // Master switch (Settings > General): when off the screen hides everything about company databases.
            // Hidden entirely unless config('tenancy.visible') (TENANCY_VISIBLE=true).
            'multitenancy' => (bool) config('tenancy.visible') && TenantManager::enabled(),
            'menus' => $menus,
            'users' => User::where('role', '!=', User::ROLE_SUPERADMIN)->orderBy('name')->get(['id', 'name', 'username', 'role']),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $slug = $this->slug($data['name']);
        // The per-company flag is only settable by a super admin while the master switch is on.
        $tenancy = $this->canSetTenancy($request) && ! empty($data['tenancy_enabled']);
        $company = Company::create([
            'name' => $data['name'], 'slug' => $slug, 'accent' => $data['accent'] ?? 'emerald', 'is_active' => $data['is_active'] ?? true,
            'tenancy_enabled' => $tenancy,
            'db_name' => $tenancy ? $this->dbName($data['db_name'] ?? null, $slug) : null,
        ]);
        $this->sync($company, $data);
        Role::provisionForCompany($company->id); // its own Admin + User roles

        return redirect('/companies')->with('flash_message', 'Company created.')->with('flash_type', 'success');
    }

    public function update(Request $request)
    {
        $company = Company::findOrFail((int) $request->input('id'));
        $data = $this->validated($request);
        $update = ['name' => $data['name'], 'accent' => $data['accent'] ?? $company->accent, 'is_active' => $data['is_active'] ?? true];
        // Everything about the own database is locked once it is ready (changing it would orphan its data), and
        // untouched while multi-tenancy is off or not allowed for this company (an existing name is kept).
        if ($this->canSetTenancy($request) && ! $company->db_ready) {
            $update['tenancy_enabled'] = ! empty($data['tenancy_enabled']);
            if ($update['tenancy_enabled']) {
                $update['db_name'] = $this->dbName($data['db_name'] ?? null, $company->slug);
            }
        }
        $company->update($update);
        $this->sync($company, $data);

        return redirect('/companies')->with('flash_message', 'Company updated.')->with('flash_type', 'success');
    }

    /**
     * Super admin only: manage a company's own database - create (database + tables), test, run tenant
     * migrations, start / stop using it. Activating is refused while the company still has data in the shared
     * database, so nothing disappears from the app.
     */
    public function database(Request $request, TenantProvisioner $tenants)
    {
        abort_unless(config('tenancy.visible'), 404);
        abort_unless($request->user()?->canManageMaintenance(), 403, 'Only a system super admin can manage company databases.');
        $data = $request->validate(['id' => ['required', 'integer'], 'action' => ['required', Rule::in(['create', 'test', 'migrate', 'move', 'moveback', 'activate', 'deactivate'])]]);
        if (! TenantManager::enabled()) {
            return back()->with('flash_message', 'Multi-tenancy is turned off (Settings > General).')->with('flash_type', 'warning');
        }
        // The tenant connection may already point at the signed-in user's company; setup work re-points it.
        TenantManager::disconnect();

        $company = Company::findOrFail($data['id']);
        if (! $company->tenancy_enabled) {
            return back()->with('flash_message', "Multi-tenancy is not enabled for {$company->name}. Turn on \"Own database for this company\" and save first.")->with('flash_type', 'warning');
        }
        if (! $company->db_name) {
            return back()->with('flash_message', 'Set a database name first and save.')->with('flash_type', 'warning');
        }

        $type = 'success';
        try {
            $msg = match ($data['action']) {
                'create' => implode(' ', $tenants->create($company)),
                'migrate' => trim($tenants->migrate($company)) ?: 'Tenant migrations: nothing to run.',
                'move' => (function () use ($tenants, $company) {
                    $copied = $tenants->moveData($company, (bool) $company->db_data_moved_at);

                    return 'Copied and verified '.array_sum($copied).' rows in '.count($copied).' tables. The shared database rows were kept. You can now start using the company database.';
                })(),
                'moveback' => (function () use ($tenants, $company) {
                    $copied = $tenants->moveBack($company);

                    return 'Copied and verified '.array_sum($copied).' rows in '.count($copied).' tables back into the shared database. '.$company->name.' now uses the shared database; its own database was left untouched.';
                })(),
                'activate' => (function () use ($tenants, $company) {
                    $tenants->activate($company);

                    return "{$company->name} now uses its own database.";
                })(),
                'deactivate' => (function () use ($tenants, $company) {
                    $tenants->deactivate($company);

                    return "{$company->name} is back on the shared database.";
                })(),
                'test' => (function () use ($tenants, $company, &$type) {
                    $r = $tenants->test($company);
                    $type = $r['ok'] ? 'success' : 'warning';

                    return $r['message'];
                })(),
            };
            Log::warning("Company #{$company->id} database '{$company->db_name}': {$data['action']} by user #{$request->user()->id}");
        } catch (\Throwable $e) {
            return back()->with('flash_message', $e->getMessage())->with('flash_type', 'danger');
        }

        return back()->with('flash_message', $msg)->with('flash_type', $type);
    }

    /** Enable/disable a company from the list. Users of a disabled company cannot sign in. */
    public function toggle(Request $request)
    {
        $company = Company::findOrFail((int) $request->input('id'));
        $company->update(['is_active' => ! $company->is_active]);

        $state = $company->is_active ? 'enabled' : 'disabled';

        return redirect('/companies')->with('flash_message', "{$company->name} {$state}.")->with('flash_type', $company->is_active ? 'success' : 'warning');
    }

    /**
     * Super admin only: put one company down (maintenance) or bring it back up.
     * Down = its cron/sync jobs stop, DB writes are blocked and its users see the maintenance page.
     */
    public function toggleDown(Request $request, CurrentCompany $current)
    {
        $data = $this->downInput($request, ['id' => ['required', 'integer'], 'down' => ['required', 'boolean']]);

        $company = Company::findOrFail($data['id']);
        $down = (bool) $data['down'];
        $this->settleAuto($company->id, $company->is_down ? $company->down_until : null); // its auto up time passed before this click
        $wasOpen = MaintenanceLog::isOpen($company->id);
        [$oldUntil, $oldMessage] = [$company->down_until, $company->down_message];

        $company->update([
            'is_down' => $down,
            'down_at' => $down ? ($wasOpen ? ($company->down_at ?? now()) : now()) : null,
            'down_until' => $down ? $this->until($data) : null,
            'down_message' => $down ? $this->message($data) : null,
        ]);
        $current->forgetDown();
        if ($down) {
            // Taking down a company that is already down only changes it; a fresh down starts a new period.
            $wasOpen
                ? MaintenanceLog::changed($company->id, $oldUntil, $company->down_until, $oldMessage, $company->down_message, $request->user())
                : MaintenanceLog::down($company->id, $company->down_until, $company->down_message, $request->user());
        } elseif ($wasOpen) {
            MaintenanceLog::upManual($company->id, $request->user());
        }
        Log::warning("Company #{$company->id} {$company->name} set ".($down ? 'DOWN (maintenance)'.($company->down_until ? ' until '.$company->down_until : '') : 'UP').' by user #'.$request->user()->id);

        return redirect('/companies')
            ->with('flash_message', $down ? "{$company->name} is now down for maintenance." : "{$company->name} is back up.")
            ->with('flash_type', $down ? 'warning' : 'success');
    }

    /** Super admin only: change the auto-up time and message of a company that is already down. */
    public function updateDown(Request $request, CurrentCompany $current)
    {
        $data = $this->downInput($request, ['id' => ['required', 'integer']]);

        $company = Company::findOrFail($data['id']);
        if (! $company->is_down) {
            return redirect('/companies')->with('flash_message', "{$company->name} is not down.")->with('flash_type', 'warning');
        }

        [$oldUntil, $oldMessage] = [$company->down_until, $company->down_message];
        $company->update(['down_until' => $this->until($data), 'down_message' => $this->message($data)]);
        $current->forgetDown();
        MaintenanceLog::changed($company->id, $oldUntil, $company->down_until, $oldMessage, $company->down_message, $request->user());
        Log::warning("Company #{$company->id} {$company->name} maintenance changed: ".($company->down_until ? 'auto up at '.$company->down_until : 'manual up').' by user #'.$request->user()->id);

        return redirect('/companies')->with('flash_message', "{$company->name}: maintenance updated.")->with('flash_type', 'success');
    }

    /** Super admin only: take EVERY company down at once (or bring them all back). Per-company switches are left as they are. */
    public function systemDown(Request $request, CurrentCompany $current)
    {
        $data = $this->downInput($request, ['down' => ['required', 'boolean']]);

        $down = (bool) $data['down'];
        $old = $current->systemInfo(); // null when not down (or its auto up time has passed)
        $this->settleAuto(null, AppSetting::get('system_down') === '1' && ! $old ? AppSetting::get('system_down_until') : null);
        $wasOpen = MaintenanceLog::isOpen(null);

        AppSetting::setMany([
            'system_down' => $down ? '1' : '0',
            'system_down_at' => $down ? ($wasOpen && $old ? ($old['since']?->toIso8601String() ?? now()->toIso8601String()) : now()->toIso8601String()) : null,
            'system_down_until' => $down ? $this->until($data)?->toIso8601String() : null,
            'system_down_message' => $down ? $this->message($data) : null,
        ]);
        $current->forgetDown();
        if ($down) {
            $wasOpen
                ? MaintenanceLog::changed(null, $old['until'] ?? null, $this->until($data), $old['message'] ?? null, $this->message($data), $request->user())
                : MaintenanceLog::down(null, $this->until($data), $this->message($data), $request->user());
        } elseif ($wasOpen) {
            MaintenanceLog::upManual(null, $request->user());
        }
        Log::warning('ALL companies set '.($down ? 'DOWN (maintenance)' : 'UP').' by user #'.$request->user()->id);
        \App\Support\PushNotifier::notify('system', null, $down ? 'System is down for maintenance' : 'System is back up', ($down ? 'All companies were taken down by ' : 'All companies were brought back by ').$request->user()->name.'.', '/companies');

        return redirect('/companies')
            ->with('flash_message', $down ? 'All companies are now down for maintenance.' : 'All companies are back up.')
            ->with('flash_type', $down ? 'warning' : 'success');
    }

    /** Super admin only: change the auto-up time and message of "Down all" while it is on. */
    public function systemUpdateDown(Request $request, CurrentCompany $current)
    {
        $data = $this->downInput($request, []);

        if (! $current->systemDown()) {
            return redirect('/companies')->with('flash_message', 'Companies are not down.')->with('flash_type', 'warning');
        }

        $old = $current->systemInfo();
        AppSetting::setMany([
            'system_down_until' => $this->until($data)?->toIso8601String(),
            'system_down_message' => $this->message($data),
        ]);
        $current->forgetDown();
        MaintenanceLog::changed(null, $old['until'] ?? null, $this->until($data), $old['message'] ?? null, $this->message($data), $request->user());
        Log::warning('ALL companies maintenance changed by user #'.$request->user()->id);

        return redirect('/companies')->with('flash_message', 'Maintenance updated for all companies.')->with('flash_type', 'success');
    }

    /**
     * Shared by every down/up endpoint: super admin only, and the super admin's own password must be
     * typed again (a wrong one fails with "Incorrect password." and nothing changes).
     */
    private function downInput(Request $request, array $rules): array
    {
        // Super admin on a system-user role only (not any role that merely has the "super" flag).
        abort_unless($request->user()?->canManageMaintenance(), 403, 'Only a system super admin can change maintenance mode.');

        // The master password is checked by the `master.pin` middleware on these routes (before this runs).
        return $request->validate($rules + [
            'message' => ['nullable', 'string', 'max:500'],
            'until' => ['nullable', 'date', 'after:now'],
        ], ['until.after' => 'The auto up time must be in the future.']);
    }

    /**
     * A down period whose planned auto up time already passed really ended then: record that "auto up" before
     * the new action, so the history does not show it as ended by hand (the cleanup task only runs every minute).
     */
    private function settleAuto(?int $companyId, $until): void
    {
        $until = $until ? Carbon::parse($until) : null;
        if ($until && $until->isPast() && MaintenanceLog::isOpen($companyId)) {
            MaintenanceLog::upAuto($companyId, $until);
        }
    }

    /** Auto-up time from the request (ISO string from the browser) in the app timezone, or null = manual up. */
    private function until(array $data): ?Carbon
    {
        return ! empty($data['until']) ? Carbon::parse($data['until'])->setTimezone(config('app.timezone')) : null;
    }

    private function message(array $data): ?string
    {
        return trim((string) ($data['message'] ?? '')) ?: null;
    }

    public function destroy(Request $request)
    {
        $company = Company::findOrFail((int) $request->input('id'));

        // A company that still has users cannot be deleted (the UI hides the button too).
        if (DB::table('company_user')->where('company_id', $company->id)->exists()) {
            return redirect('/companies')->with('flash_message', 'Remove all users from this company before deleting it.')->with('flash_type', 'danger');
        }

        if ($why = $company->activeChildren()) {
            return redirect('/companies')->with('flash_message', 'Cannot delete: this company still has '.$why.'.')->with('flash_type', 'danger');
        }

        // Soft delete: assignments and settings stay, and the company's own roles go with it so it can be restored.
        DB::transaction(function () use ($company) {
            Role::where('company_id', $company->id)->get()->each->delete();
            $company->delete();
        });

        return redirect('/companies')->with('flash_message', 'Company deleted. It can be restored from "Show deleted".')->with('flash_type', 'success');
    }

    public function restore(Request $request)
    {
        $company = Company::onlyTrashed()->findOrFail((int) $request->input('id'));

        DB::transaction(function () use ($company) {
            $company->restore();
            Role::onlyTrashed()->where('company_id', $company->id)->get()->each->restore();
        });

        return redirect('/companies')->with('flash_message', 'Company restored.')->with('flash_type', 'success');
    }

    public function switch(Request $request, CurrentCompany $current)
    {
        abort_unless($request->user()?->canSwitchCompany(), 403, 'Only super admins and developers can switch company.');

        if (! $current->switchTo((int) $request->input('company_id'))) {
            abort(403, 'You are not assigned to that company.');
        }

        return redirect()->back()->with('flash_message', 'Switched company.')->with('flash_type', 'success');
    }

    /** Super admin only: change the accent colour of the company currently being worked in. */
    public function accent(Request $request, CurrentCompany $current)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403, 'Only super admins can change the accent color.');
        $data = $request->validate(['accent' => ['required', Rule::in(self::ACCENTS)]]);

        $company = $current->current();
        abort_unless($company, 404);
        $company->update(['accent' => $data['accent']]);

        return redirect()->back();
    }

    /** Super admin only, and only while the master switch (Settings > General) is on. */
    private function canSetTenancy(Request $request): bool
    {
        return config('tenancy.visible') && TenantManager::enabled() && (bool) $request->user()?->canManageMaintenance();
    }

    private function validated(Request $request): array
    {
        // A company can already hold super-admin-only (or since-deleted) menus that this screen never lists; the form sends
        // them back with the rest. Drop them here instead of failing the whole save; sync() leaves those rows as they are.
        $offered = MenuItem::whereNotIn('menu_key', self::SUPER_ONLY)->pluck('menu_key')->all();
        $request->merge(['menu_keys' => array_values(array_intersect((array) $request->input('menu_keys', []), $offered))]);

        return $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('companies', 'name')->ignore($request->input('id'))],
            'is_active' => ['boolean'],
            'accent' => ['nullable', Rule::in(self::ACCENTS)],
            'tenancy_enabled' => ['nullable', 'boolean'],
            // Only checked while multi-tenancy is on; when off the field is hidden and ignored.
            'db_name' => TenantManager::enabled()
                ? ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/', Rule::unique('companies', 'db_name')->ignore($request->input('id'))]
                : ['nullable'],
            'voice_agent' => ['nullable', 'boolean'],
            'socket' => ['nullable', 'boolean'],
            'menu_keys' => ['array'],
            'menu_keys.*' => ['string', Rule::exists('menu_items', 'menu_key')->whereNull('deleted_at'), Rule::notIn(self::SUPER_ONLY)],
            'user_ids' => ['array'],
            'user_ids.*' => ['integer', Rule::exists('users', 'id')->whereNull('deleted_at')],
        ], ['name.unique' => 'A company with this name already exists (it may be under "Show deleted" - restore it instead).']);
    }

    private function sync(Company $company, array $data): void
    {
        DB::transaction(function () use ($company, $data) {
            // Only the menus this screen offers are replaced; the company's super-admin-only rows are kept.
            DB::table('company_menus')->where('company_id', $company->id)->whereNotIn('menu_key', self::SUPER_ONLY)->delete();
            $rows = collect($data['menu_keys'] ?? [])->unique()->map(fn ($k) => ['company_id' => $company->id, 'menu_key' => $k])->all();
            if ($rows) {
                DB::table('company_menus')->insert($rows);
            }

            $company->users()->sync(collect($data['user_ids'] ?? [])->unique()->all());
        });

        // Footer Voice agent for this company (super admin screen; the field is absent only for odd clients, then nothing changes).
        if (array_key_exists('voice_agent', $data)) {
            AppSetting::setForCompany($company->id, 'voice_agent_enabled', $data['voice_agent'] ? '1' : '0');
        }
        // Socket (live updates) for this company: same switch as Settings > General > Socket connection.
        if (array_key_exists('socket', $data)) {
            AppSetting::setForCompany($company->id, 'reverb_enabled', $data['socket'] ? '1' : '0');
        }
    }

    /** Database name for a company: what was typed, else tenant_<slug> (letters, digits and underscores only). */
    private function dbName(?string $given, string $slug): string
    {
        $given = trim((string) $given);

        return $given !== '' ? $given : 'tenant_'.Str::limit(str_replace('-', '_', $slug), 55, '');
    }

    private function slug(string $name): string
    {
        $base = Str::slug($name) ?: 'company';
        $slug = $base;
        for ($i = 2; Company::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
