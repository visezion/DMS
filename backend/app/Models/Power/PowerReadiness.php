<?php

namespace App\Models\Power;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Device;
use Illuminate\Database\Eloquent\Model;

/** What one PC reported about waking up, plus the proof DMS collected (see PowerReadinessIngestor and PowerWakeProof). One row per PC. */
class PowerReadiness extends Model
{
    use BelongsToTenant;

    protected $table = 'power_readiness';
    protected $primaryKey = 'device_id';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'report' => 'array', 'checked_at' => 'datetime', 'verified_wake_at' => 'datetime',
        ];
    }

    /** @return array<string,string> */
    public function tenantParents(): array
    {
        return ['device_id' => Device::class];
    }
}
