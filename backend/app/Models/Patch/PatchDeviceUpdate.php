<?php

namespace App\Models\Patch;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PatchDeviceUpdate extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'patch_device_updates';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'installed_at' => 'datetime'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
            'patch_update_id' => \App\Models\Patch\PatchUpdate::class,
        ];
    }
}
