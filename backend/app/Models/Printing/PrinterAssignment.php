<?php

namespace App\Models\Printing;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A printer wanted on one device or on every device of a group (target_type device|group). */
class PrinterAssignment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'printer_assignments';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['printer_id' => Printer::class];
    }
}
