<?php

namespace App\Models\GroupPolicy;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Device;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One GPO in a PC's latest report: applied or denied (with the reason), for the computer or the user part. */
class GpoDeviceReportGpo extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'gpo_device_report_gpos';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['device_id' => Device::class];
    }
}
