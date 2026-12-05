<?php

namespace App\Models\GroupPolicy;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\NormalizesDatesToAppTimezone;
use App\Models\Device;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** The latest Group Policy report of one PC, as collected by the agent (gpresult /x, computer and the signed-in user). */
class GpoDeviceReport extends Model
{
    use BelongsToTenant;
    use HasUuids;
    use NormalizesDatesToAppTimezone; // the agent reports UTC ("...Z") times

    protected $table = 'gpo_device_reports';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'collected_at' => 'datetime', 'last_refresh_at' => 'datetime', 'computer' => 'array', 'user' => 'array',
            'refresh' => 'array', 'protection' => 'array', 'error_count' => 'integer',
        ];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['device_id' => Device::class];
    }
}
