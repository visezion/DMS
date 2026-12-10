<?php

namespace App\Models\Printing;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Device;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Last status the agent reported for one printer on one device. */
class PrintDeviceState extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'print_device_states';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['observed_at' => 'datetime'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['device_id' => Device::class, 'printer_id' => Printer::class];
    }
}
