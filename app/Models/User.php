<?php

namespace App\Models;

use App\Support\Avatar;
use App\Support\IpWhitelist;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Modules\Company\Models\Company;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Traits\HasUserstamps;
use Modules\Core\Traits\UsesCentralConnection;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;
    use HasUserstamps;
    use SoftDeletes;

    use UsesCentralConnection;

    /** Slugs of the built-in roles seeded by the roles migration. */
    public const ROLE_USER = 'user';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_SUPERADMIN = 'superadmin';

    public const ROLE_DEVELOPER = 'developer';

    protected $fillable = [
        'name',
        'username',
        'email',
        'avatar',
        'password',
        'role',
        'is_active',
        'is_system_user',
        'created_by',
        'allowed_ips',
        'two_factor_policy',
    ];

    protected static function booted(): void
    {
        // Keep the flag in step with the role (system roles => system user).
        static::saving(function (self $user) {
            if ($user->isDirty('role') || ! $user->exists) {
                $user->is_system_user = (bool) Role::where('slug', $user->role)->value('is_system_user');
            }
        });
    }

    protected $hidden = [
        'password',
        'remember_token',
        'password_reset_token',
        'master_password',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            // Reversible on purpose: the master password can be shown again (after the login password) in Profile.
            'master_password' => 'encrypted',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            // Sign-in IP whitelist: JSON list of IPs / CIDR ranges (null or [] = from anywhere).
            'allowed_ips' => 'array',
            'is_active' => 'boolean',
            'can_use_master_pin' => 'boolean',
            'is_system_user' => 'boolean',
            'last_login_at' => 'datetime',
            'password_reset_expires' => 'datetime',
        ];
    }

    /** Two-factor login is on (secret saved AND confirmed with a first code). */
    public function hasTwoFactor(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    public const TWO_FACTOR_POLICIES = ['default', 'exempt', 'off'];

    /** 2FA is available to this user (policy is not "off"). */
    public function twoFactorAvailable(): bool
    {
        return ($this->two_factor_policy ?: 'default') !== 'off'
            && (\Modules\Settings\Models\AppSetting::ruleOn('allow_two_factor') || $this->hasTwoFactor()); // switch off: hide only, an existing setup stays manageable
    }

    /** The company (Settings > General) requires 2FA and this user is not exempt from it. */
    public function twoFactorRequired(): bool
    {
        return ($this->two_factor_policy ?: 'default') === 'default'
            && \Modules\Settings\Models\AppSetting::ruleOn('allow_two_factor')
            && \Modules\Settings\Models\AppSetting::get('require_two_factor') === '1';
    }

    /** The IPs / ranges this user may sign in from (empty = no restriction). @return list<string> */
    public function allowedIpList(): array
    {
        return array_values(array_filter((array) ($this->allowed_ips ?? []), fn ($e) => is_string($e) && $e !== ''));
    }

    public function hasIpRestriction(): bool
    {
        return $this->allowedIpList() !== [];
    }

    /** May this user sign in (and stay signed in) from $ip? Always true when no whitelist is set. */
    public function ipAllowed(?string $ip): bool
    {
        return IpWhitelist::matches($ip, $this->allowedIpList());
    }

    /** Why sign-in is refused for an IP that is not on the list (shown on the login page). */
    public function ipBlockedMessage(?string $ip): string
    {
        return 'Sign-in is not allowed from this network'.($ip ? " (IP {$ip})" : '').'. Ask an administrator to add it.';
    }

    /** May use a master password: super admins always, everybody else only after a super admin allowed it (User form). */
    public function canUseMasterPin(): bool
    {
        return $this->isSuperAdmin() || (bool) $this->can_use_master_pin;
    }

    /** A master password (PIN) has been set. It is exactly 4 digits; an older 5-6 digit one counts as not set (set a new one). */
    public function hasMasterPin(): bool
    {
        return preg_match('/^\d{4}$/', (string) $this->master_password) === 1;
    }

    /** Public URL of the profile picture, or null when the user has none. */
    public function getAvatarUrlAttribute(): ?string
    {
        return Avatar::url($this->avatar);
    }

    public function createdBy()
    {
        return $this->belongsTo(self::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(self::class, 'updated_by');
    }

    /** The Role row this user belongs to (users.role holds the role slug). */
    public function roleModel()
    {
        return $this->belongsTo(Role::class, 'role', 'slug');
    }

    /** Companies this user is assigned to (developers may have several). */
    public function companies()
    {
        return $this->belongsToMany(Company::class, 'company_user');
    }

    public function setEmailAttribute(?string $value): void
    {
        $value = $value === null ? '' : mb_strtolower(trim($value));
        $this->attributes['email'] = $value === '' ? null : $value;
    }

    public function setUsernameAttribute(?string $value): void
    {
        $value = $value === null ? '' : mb_strtolower(trim($value));
        $this->attributes['username'] = $value === '' ? null : $value;
    }

    public function setNameAttribute(string $value): void
    {
        $this->attributes['name'] = trim($value);
    }

    /** Super roles bypass every permission check. */
    /** On a system-user role (Super Admin, Developer): may see and manage system roles and users. */
    public function isSystemUser(): bool
    {
        return (bool) $this->is_system_user;
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->roleModel?->is_super;
    }

    /**
     * Maintenance (down/up, Danger zone): only a super admin whose role is a system-user role
     * (users.is_system_user AND roles.is_super). A custom role that merely has "super" does not qualify.
     */
    public function canManageMaintenance(): bool
    {
        return $this->isSuperAdmin() && $this->isSystemUser();
    }

    public function isDeveloper(): bool
    {
        return $this->role === self::ROLE_DEVELOPER;
    }

    /** Platform-only menus (Cron Jobs, Laravel Log): super admins and developers, never company admins. */
    public function canUsePlatformMenus(): bool
    {
        return $this->isSuperAdmin() || $this->isDeveloper();
    }

    /** Only super admins and developers may switch between companies. */
    public function canSwitchCompany(): bool
    {
        return $this->isSuperAdmin() || $this->isDeveloper();
    }

    /** Only super admins see every company; developers see just the ones assigned to them. */
    public function seesAllCompanies(): bool
    {
        return $this->isSuperAdmin();
    }

    /** True when both the account and its role are active. */
    public function canAuthenticate(): bool
    {
        return $this->is_active && (bool) $this->roleModel?->is_active && $this->hasActiveCompany();
    }

    /**
     * Super admins always get in (they re-enable companies). Everyone else, developers included,
     * needs an active company they are assigned to.
     */
    public function hasActiveCompany(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return Company::where('is_active', true)
            ->whereIn('id', DB::table('company_user')->where('user_id', $this->id)->select('company_id'))
            ->exists();
    }

    /** Why sign-in is refused, shown on the login page. */
    public function authBlockedMessage(): string
    {
        if ($this->is_active && $this->roleModel?->is_active && ! $this->hasActiveCompany()) {
            return 'Your company is disabled. Please contact an administrator.';
        }

        return 'Your account is inactive. Please contact an administrator.';
    }

    /** Human readable role name for display. */
    public function roleLabel(): string
    {
        return $this->roleModel?->name ?? ucfirst($this->role);
    }

    /**
     * Whether this user may edit/delete/toggle $target: only super users
     * may manage other super users.
     */
    public function canManageUser(self $target): bool
    {
        return $this->isSuperAdmin() || ! $target->isSuperAdmin();
    }

    /** Roles this user may assign to others (super roles only by super users). */
    public function assignableRoles()
    {
        return Role::where('is_active', true)
            ->visibleToCompany(app(CurrentCompany::class)->id())
            ->when(! $this->isSuperAdmin(), fn ($q) => $q->where('is_super', false)->where('slug', '!=', self::ROLE_DEVELOPER))
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);
    }
}
