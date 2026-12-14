<?php

namespace App\Models\SoftwareUsage;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A program the organization pays for and wants to watch: how it is recognized (exe file names, optional path text, optional
 * installed-software name), how many seats are owned and what a seat costs.
 */
class LicensedProgram extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'licensed_programs';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['match_exe' => 'array', 'seats_owned' => 'integer', 'cost_per_seat' => 'decimal:2'];
    }

    /** @return list<string> the exe names, lower-cased */
    public function exeNames(): array
    {
        return array_values(array_unique(array_map(fn ($e) => mb_strtolower(trim((string) $e)), (array) $this->match_exe)));
    }
}
