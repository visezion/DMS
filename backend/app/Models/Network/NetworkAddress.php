<?php

namespace App\Models\Network;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class NetworkAddress extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'network_addresses';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'mac_changed_at' => 'datetime', 'conflict_at' => 'datetime', 'seen_count' => 'integer', 'ip_int' => 'integer'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'subnet_id' => \App\Models\Network\NetworkSubnet::class,
            'device_id' => \App\Models\Device::class,
        ];
    }
}
