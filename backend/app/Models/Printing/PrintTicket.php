<?php

namespace App\Models\Printing;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Device;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A Windows PrintTicket (uploaded, or read from a PC), checked by PrintTicketXml before it is stored. */
class PrintTicket extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const SOURCES = ['upload', 'captured'];

    protected $table = 'print_tickets';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['source_device_id' => Device::class];
    }
}
