<?php

namespace App\Models\Power;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One device group or one PC covered by a power schedule (target_type device|group). */
class PowerScheduleTarget extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'power_schedule_targets';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['schedule_id' => PowerSchedule::class];
    }
}
