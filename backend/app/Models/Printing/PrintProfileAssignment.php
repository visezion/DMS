<?php

namespace App\Models\Printing;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A print profile given to one device or to every device of a group (target_type device|group). */
class PrintProfileAssignment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'print_profile_assignments';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['profile_id' => PrintProfile::class];
    }
}
