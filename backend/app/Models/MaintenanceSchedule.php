<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\NormalizesDatesToAppTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MaintenanceSchedule extends Model
{
    use BelongsToTenant;
    use HasUuids;
    use NormalizesDatesToAppTimezone;

    protected $table = 'maintenance_schedules';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'weekdays' => 'array',
            'tasks' => 'array',
            'notify' => 'array',
            'require_no_users' => 'boolean',
            'lock_users' => 'boolean',
            'enabled' => 'boolean',
            'recurrence_interval' => 'integer',
            'day_of_month' => 'integer',
            'duration_minutes' => 'integer',
            'restart_delay_seconds' => 'integer',
            'max_concurrency' => 'integer',
            'next_run_at' => 'datetime',
            'last_run_at' => 'datetime',
        ];
    }

    public function executions(): HasMany
    {
        return $this->hasMany(MaintenanceExecution::class, 'schedule_id');
    }
}
