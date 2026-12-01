<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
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
        // platform user (no tenant) and hold the permission explicitly through a role.
        if (str_starts_with($permissionSlug, 'platform.')) {
            if (! empty($this->tenant_id)) {
                return false;
            }

            return $this->roles()
                ->whereHas('permissions', fn ($q) => $q->where('slug', $permissionSlug))
                ->exists();
        }

        if ($this->roles()->where('slug', 'super-admin')->exists()) {
            return true;
        }

        return $this->roles()
            ->whereHas('permissions', fn ($q) => $q->where('slug', $permissionSlug))
            ->exists();
    }
}
