<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The built-in DMS Authentication Service of an organisation. Only the SHA-256 of its local token is stored (the token is a long
 * random string); the plain token exists once, in a file on the server host. The hash is never serialised. The service's registered public key (not a secret) lives here too, for sealed secret delivery.
 */
class IdentityLogonService extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const ENABLED = 'enabled';
    public const DISABLED = 'disabled';

    protected $table = 'identity_logon_services';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';
    protected $hidden = ['token_hash', 'prev_token_hash'];

    protected function casts(): array
    {
        return [
            'token_rotated_at' => 'datetime', 'last_seen_at' => 'datetime', 'health_at' => 'datetime', 'health' => 'array',
            'key_registered_at' => 'datetime', 'key_confirmed_at' => 'datetime', 'prev_key_until' => 'datetime', 'key_rotation_until' => 'datetime',
            'prev_token_until' => 'datetime', 'revoked_at' => 'datetime', 'allow_legacy_unsealed' => 'boolean',
            'legacy_last_served_at' => 'datetime', 'sealed_last_served_at' => 'datetime',
        ];
    }
}
