<?php

namespace App\Models\Patch;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PatchDeviceScan extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'patch_device_scans';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['scanned_at' => 'datetime', 'reboot_required' => 'boolean', 'frozen_session' => 'boolean', 'history' => 'array', 'last_install' => 'array'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
        ];
    }
}
