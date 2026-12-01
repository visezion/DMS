<?php

namespace App\Models\Patch;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PatchApproval extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'patch_approvals';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['automatic' => 'boolean', 'decided_at' => 'datetime'];
    }
}
