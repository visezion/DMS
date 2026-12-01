<?php

namespace App\Models\Network;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class NetworkMacPort extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'network_mac_ports';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['seen_at' => 'datetime', 'if_index' => 'integer', 'vlan_key' => 'integer'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'switch_id' => \App\Models\Network\NetworkSwitch::class,
        ];
    }
}
