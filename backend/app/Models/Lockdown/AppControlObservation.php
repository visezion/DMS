<?php

namespace App\Models\Lockdown;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AppControlObservation extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'app_control_observations';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'dms_component' => 'boolean'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
        ];
    }
}
