<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\Tenancy;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;
    use BelongsToTenant;
    use HasFactory;
    use Notifiable;

    protected $fillable = [
        'tenant_id',
        'name',
        'email',
        'password',
        'is_active',
        'mfa_enabled',
        'mfa_secret',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'mfa_secret',
        'mfa_recovery_codes',
        'mfa_last_step',
    ];

    protected static function booted(): void
    {
        // A password change (or reset) invalidates every API token of the account.
        static::updated(function (User $user): void {
            if ($user->wasChanged('password')) {
                $user->forceFill(['password_changed_at' => now()])->saveQuietly();
                $user->tokens()->delete();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'password_changed_at' => 'datetime',
            'mfa_enabled' => 'boolean',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function hasPermission(string $permissionSlug): bool
    {
        if (! $this->is_active) {
            return false;
        }

        // Platform-level permissions never come from the tenant-scoped `super-admin` slug: the user must be a
        // platform user (no tenant) and hold the permission explicitly through a role. Evaluated as platform because
        // those roles carry no tenant.
        if (str_starts_with($permissionSlug, 'platform.')) {
            if (! empty($this->tenant_id)) {
                return false;
            }

            return Tenancy::runAsPlatform(fn (): bool => $this->roles()
                ->whereHas('permissions', fn ($q) => $q->where('slug', $permissionSlug))
                ->exists());
        }

        // Inside a tenant context only that tenant's roles count (the roles relation is tenant scoped). With no context
        // at all (a platform user who has not selected an organisation) the user's own role assignments decide.
        $context = app(TenantContext::class);
        $evaluate = fn (): bool => $this->roles()->where('slug', 'super-admin')->exists()
            || $this->roles()
                ->whereHas('permissions', fn ($q) => $q->where('slug', $permissionSlug))
                ->exists();

        return $context->tenantId() === null && ! $context->isPlatform()
            ? Tenancy::runAsPlatform($evaluate)
            : $evaluate();
    }

    /** NULL tenant = platform identity (user/role); in a standalone install those belong to the one organisation. */
    public function tenantAllowsPlatformRows(): bool
    {
        return true;
    }
}
