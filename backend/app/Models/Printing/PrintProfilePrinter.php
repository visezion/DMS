<?php

namespace App\Models\Printing;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One printer of a print profile, with the settings the profile gives it (PrintSettings) and an optional base PrintTicket. */
class PrintProfilePrinter extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'print_profile_printers';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['settings' => 'array', 'sort' => 'integer'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['profile_id' => PrintProfile::class, 'printer_id' => Printer::class, 'print_ticket_id' => PrintTicket::class];
    }
}
