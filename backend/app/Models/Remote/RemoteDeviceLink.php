<?php

namespace App\Models\Remote;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RemoteDeviceLink extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'remote_device_links';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['settings' => 'array', 'confirmed_at' => 'datetime'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
        ];
    }
}
