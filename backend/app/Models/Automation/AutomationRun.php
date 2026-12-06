<?php

namespace App\Models\Automation;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutomationRun extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const FINISHED = ['succeeded', 'failed', 'cancelled', 'rejected', 'timed_out'];

    protected $table = 'automation_runs';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(AutomationWorkflow::class, 'workflow_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(AutomationRunStep::class, 'run_id')->orderBy('seq');
    }

    public function isFinished(): bool
    {
        return in_array($this->status, self::FINISHED, true);
    }

    protected function casts(): array
    {
        return [
            'definition' => 'array', 'context' => 'array', 'dry_run' => 'boolean', 'approved' => 'boolean', 'cancel_requested' => 'boolean',
            'wait_until' => 'datetime', 'step_started_at' => 'datetime', 'locked_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime',
            'cursor' => 'integer', 'attempt' => 'integer', 'device_count' => 'integer', 'error_count' => 'integer',
        ];
    }
}
