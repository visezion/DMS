<?php

namespace App\Models\Network;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class NetworkSubnet extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'network_subnets';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['sweep_enabled' => 'boolean', 'vlan_id' => 'integer', 'prefix' => 'integer', 'network_int' => 'integer', 'sweep_interval_hours' => 'integer', 'last_sweep_at' => 'datetime', 'last_discovered_at' => 'datetime'];
    }
}
