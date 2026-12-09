<?php

namespace App\Models\Printing;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Device;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Per-device print reconcile state: desired/queued/applied hash, status, refusal, backoff. */
class PrintDeviceSync extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'print_device_syncs';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['dirty' => 'boolean', 'attempts' => 'integer', 'next_attempt_at' => 'datetime', 'last_result_at' => 'datetime'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['device_id' => Device::class];
    }
}
