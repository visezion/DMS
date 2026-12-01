<?php

namespace App\Models\Remote;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RemoteSession extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'remote_sessions';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['unattended' => 'boolean', 'cleanup' => 'array', 'approved_at' => 'datetime', 'expires_at' => 'datetime', 'link_issued_at' => 'datetime', 'started_at' => 'datetime', 'ended_at' => 'datetime', 'max_minutes' => 'integer'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
        ];
    }
}
