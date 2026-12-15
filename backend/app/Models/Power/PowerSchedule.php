<?php

namespace App\Models\Power;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A weekly wake / shutdown plan for a set of groups and PCs (see PowerScheduleService). */
class PowerSchedule extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'power_schedules';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean', 'skip_if_signed_in' => 'boolean', 'keep_relay' => 'boolean', 'days' => 'array', 'exclude_dates' => 'array',
            'warn_minutes' => 'integer', 'armed_at' => 'datetime',
        ];
    }

    /** @return list<int> */
    public function dayList(): array
    {
        return array_values(array_unique(array_map('intval', (array) $this->days)));
    }

    /** @return list<string> */
    public function excludedDates(): array
    {
        return array_values(array_map('strval', (array) $this->exclude_dates));
    }
}
