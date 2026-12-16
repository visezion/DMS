<?php

namespace App\Models\Power;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One wake or shutdown of a schedule at one due instant, with the outcome per PC in `details` (keyed by device id). */
class PowerScheduleRun extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'power_schedule_runs';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['scheduled_for' => 'datetime', 'details' => 'array'];
    }

    /** @return array<string,array<string,mixed>> */
    public function entries(): array
    {
        return is_array($this->details) ? $this->details : [];
    }

    /** How many PCs of this run ended with the given outcome (for outcomes without their own counter column, such as kept_on_relay). */
    public function outcomeCount(string $outcome): int
    {
        return count(array_filter($this->entries(), fn ($e): bool => is_array($e) && ($e['outcome'] ?? null) === $outcome));
    }

    /** @return array<string,string> */
    public function tenantParents(): array
    {
        return ['schedule_id' => PowerSchedule::class];
    }
}
