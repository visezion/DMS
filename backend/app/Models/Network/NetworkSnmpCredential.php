<?php

namespace App\Models\Network;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class NetworkSnmpCredential extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'network_snmp_credentials';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';
    protected $hidden = ['secrets'];

    protected function casts(): array
    {
        return ['secrets' => \App\Casts\TolerantEncryptedArray::class];
    }
}
