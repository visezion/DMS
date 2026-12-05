<?php

namespace App\Models\Patch;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PatchRing extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'patch_rings';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['pause_updates' => 'boolean', 'no_auto_reboot_with_logged_on_users' => 'boolean', 'exclude_drivers' => 'boolean', 'requires_approval' => 'boolean', 'auto_approve' => 'array', 'quality_deferral_days' => 'integer', 'feature_deferral_days' => 'integer', 'sort_order' => 'integer'];
    }
}
