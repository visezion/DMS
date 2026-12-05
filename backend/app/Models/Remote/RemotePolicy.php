<?php

namespace App\Models\Remote;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RemotePolicy extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'remote_policies';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['require_approval' => 'boolean', 'max_minutes' => 'integer', 'consent_timeout_seconds' => 'integer'];
    }
}
