<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\MorphTo;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * API token bound to the tenant of its owner at creation time (tenant_id). The tenant middleware refuses a token whose
 * owner has since moved to another organisation. Platform-level model: tokens are resolved before any tenant exists.
 */
class PersonalAccessToken extends SanctumPersonalAccessToken
{
    protected $fillable = [
        'name',
        'token',
        'abilities',
        'expires_at',
        'tenant_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $token): void {
            if (empty($token->tenant_id) && $token->tokenable_type === User::class) {
                $tenantId = User::query()->withoutGlobalScopes()->whereKey($token->tokenable_id)->value('tenant_id');
                $token->tenant_id = is_string($tenantId) && $tenantId !== '' ? $tenantId : null;
            }
        });
    }

    public function tokenable(): MorphTo
    {
        return parent::tokenable()->withoutGlobalScope('tenant');
    }
}
