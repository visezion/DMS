<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AgentPolicy extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'requires_approval' => 'boolean',
            'decided_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }
}
