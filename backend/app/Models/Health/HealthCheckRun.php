<?php

namespace App\Models\Health;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One run of the health check: the checks (server and test PC) and how the run ended. */
class HealthCheckRun extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const RUNNING = 'running';
    public const PASSED = 'passed';
    public const WARNING = 'warning';
    public const FAILED = 'failed';

    protected $table = 'health_check_runs';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['results' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
