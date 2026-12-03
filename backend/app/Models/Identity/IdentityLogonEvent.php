<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One sign-in attempt reported by a bridge. There is no password column and none is ever accepted. */
class IdentityLogonEvent extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'identity_logon_events';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['at' => 'datetime', 'timings' => 'array', 'latency_ms' => 'integer'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['service_id' => IdentityLogonService::class];
    }
}
