<?php

namespace App\Models\Automation;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AutomationWorkflowVersion extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;
    protected $table = 'automation_workflow_versions';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['definition' => 'array', 'created_at' => 'datetime', 'version' => 'integer'];
    }
}
