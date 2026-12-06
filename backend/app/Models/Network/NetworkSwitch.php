<?php

namespace App\Models\Network;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class NetworkSwitch extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'network_switches';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'port' => 'integer', 'poll_interval_minutes' => 'integer', 'last_polled_at' => 'datetime', 'last_attempt_at' => 'datetime', 'sys_uptime_seconds' => 'integer', 'warnings' => 'array'];
    }
}
