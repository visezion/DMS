<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConfidenceEvidence extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasUuids;

    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'factor_weight' => 'float',
            'factor_value' => 'float',
            'notes' => 'array',
        ];
    }

    public function decision(): BelongsTo
    {
        return $this->belongsTo(AutonomousDecision::class, 'decision_id');
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'decision_id' => \App\Models\AutonomousDecision::class,
        ];
    }
}
