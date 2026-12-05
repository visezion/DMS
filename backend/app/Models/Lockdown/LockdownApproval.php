<?php

namespace App\Models\Lockdown;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class LockdownApproval extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'lockdown_approvals';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['proposed_config' => 'array', 'gate_snapshot' => 'array', 'decided_at' => 'datetime', 'expires_at' => 'datetime'];
    }
}
