<?php

namespace App\Models\Patch;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PatchRunDevice extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'patch_run_devices';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['protected' => 'boolean', 'thawed' => 'boolean', 'alerted' => 'boolean', 'state_since' => 'datetime', 'approved_updates' => 'array', 'installed' => 'array', 'failed' => 'array', 'timeline' => 'array', 'reboot_cycles' => 'integer'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
            'run_id' => \App\Models\Patch\PatchRun::class,
        ];
    }
}
