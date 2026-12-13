<?php

namespace App\Models\Printing;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Device;
use App\Models\DmsJob;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** The options of one printer as a PC reported them (job print_capture, read only). */
class PrintCapture extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'print_captures';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['capabilities' => 'array', 'current' => 'array'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['device_id' => Device::class, 'job_id' => DmsJob::class, 'print_ticket_id' => PrintTicket::class];
    }
}
