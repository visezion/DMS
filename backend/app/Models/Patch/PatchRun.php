<?php

namespace App\Models\Patch;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PatchRun extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'patch_runs';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    public function devices(): HasMany
    {
        return $this->hasMany(PatchRunDevice::class, 'run_id');
    }

    protected function casts(): array
    {
        return ['window_start' => 'datetime', 'window_end' => 'datetime', 'approved_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'allow_reboot' => 'boolean', 'touches_protected' => 'boolean', 'summary' => 'array', 'max_reboot_cycles' => 'integer', 'max_concurrency' => 'integer'];
    }
}
