<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** The Windows package (credential provider + service) delivered by identity_logon_install. Hash and size are computed by the server. */
class IdentityLogonPackage extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'identity_logon_packages';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }
}
