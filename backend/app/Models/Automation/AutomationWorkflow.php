<?php

namespace App\Models\Automation;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutomationWorkflow extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'automation_workflows';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class, 'workflow_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AutomationWorkflowVersion::class, 'workflow_id');
    }

    protected function casts(): array
    {
        return ['definition' => 'array', 'pre_approved' => 'boolean', 'pre_approved_at' => 'datetime', 'published_at' => 'datetime', 'last_scheduled_at' => 'datetime', 'version' => 'integer'];
    }
}
