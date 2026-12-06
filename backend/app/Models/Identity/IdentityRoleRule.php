<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A role rule: people matching its conditions (and none of its exceptions) get the target OU and DMS security groups in Samba AD. */
class IdentityRoleRule extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'identity_role_rules';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['conditions' => 'array', 'exceptions' => 'array', 'ad_groups' => 'array', 'enabled' => 'boolean', 'privileged' => 'boolean'];
    }
}
