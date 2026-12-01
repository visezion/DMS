<?php

namespace App\Models\Lockdown;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AppControlReport extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'app_control_reports';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['report' => 'array', 'audit_started_at' => 'datetime', 'enforced_since_at' => 'datetime', 'kill_switch_at' => 'datetime', 'collected_at' => 'datetime', 'reboot_required' => 'boolean', 'dms_policy_present' => 'boolean', 'events_available' => 'boolean'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
        ];
    }
}
