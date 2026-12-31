<?php

namespace App\Models;

use App\Enums\Permission;
use App\Enums\Role;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasFactory, Notifiable;

    /**
     * The fields that can be mass-assigned.
     * We added: account_id, phone, role, last_login_at
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'account_id',
        'phone',
        'role',
        'last_login_at',
    ];

    /**
     * Fields hidden from JSON output (e.g. API responses).
     * Never expose passwords.
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Cast these columns to specific PHP types automatically.
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password'          => 'hashed',
        'last_login_at'     => 'datetime',
        'is_active' => 'boolean',
        'is_platform_admin' => 'boolean',
        'two_factor_secret' => 'encrypted',
        'two_factor_recovery_codes' => 'encrypted:array',
        'two_factor_confirmed_at' => 'datetime',
    ];

    // ── RELATIONSHIPS ──────────────────────────────────────────

    /**
     * The account (company) this user belongs to.
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    // ── HELPER METHODS ─────────────────────────────────────────

    /**
     * Check if this user has a specific role.
     * Usage: $user->hasRole('owner') or $user->hasRole(['owner', 'admin'])
     */
    public function hasRole(string|array $role): bool
    {
        $currentRole = $this->role ?: 'owner';

        if (is_array($role)) {
            return in_array($currentRole, $role);
        }

        return $currentRole === $role;
    }

    /**
     * Whether this user's role grants a billing permission.
     * Unknown roles and inactive users get nothing.
     */
    public function hasPermission(Permission|string $permission): bool
    {
        $permission = $permission instanceof Permission ? $permission : Permission::tryFrom($permission);
        $role = Role::tryFrom((string) $this->role);

        if ($permission === null || $role === null || $this->is_active === false) {
            return false;
        }

        return $role->allows($permission);
    }

    /**
     * Update the last_login_at timestamp to right now.
     * Call this in your login controller.
     */
    public function recordLogin(): void
    {
        $this->update(['last_login_at' => now()]);
    }

    /**
     * Whether this user has finished setting up two-factor authentication.
     */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /**
     * Whether this staff member may still use the account.
     */
    public function isActiveStaff(): bool
    {
        return $this->is_active !== false;
    }
}
