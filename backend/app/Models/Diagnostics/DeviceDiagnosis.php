<?php

namespace App\Models\Diagnostics;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Device;
use App\Models\DmsJob;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One "Diagnose this PC" request: what the PC reported (cleaned) and the findings worked out from it and from the server's own data. */
class DeviceDiagnosis extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const REQUESTED = 'requested';
    public const RECEIVED = 'received';
    public const FAILED = 'failed';
    public const TIMED_OUT = 'timed_out';

    protected $table = 'device_diagnoses';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['report' => 'array', 'findings' => 'array', 'requested_at' => 'datetime', 'received_at' => 'datetime'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['device_id' => Device::class, 'job_id' => DmsJob::class];
    }

    public function isWaiting(): bool
    {
        return $this->status === self::REQUESTED;
    }
}
