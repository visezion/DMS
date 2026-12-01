<?php

namespace App\Models\Network;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class NetworkPort extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'network_ports';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['polled_at' => 'datetime', 'if_index' => 'integer', 'speed_mbps' => 'integer', 'in_octets' => 'integer', 'out_octets' => 'integer', 'in_bps' => 'integer', 'out_bps' => 'integer'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'switch_id' => \App\Models\Network\NetworkSwitch::class,
        ];
    }
}
