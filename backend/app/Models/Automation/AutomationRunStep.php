<?php

namespace App\Models\Automation;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AutomationRunStep extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;
    protected $table = 'automation_run_steps';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['output' => 'array', 'simulated' => 'boolean', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'seq' => 'integer', 'attempt' => 'integer'];
    }
}
