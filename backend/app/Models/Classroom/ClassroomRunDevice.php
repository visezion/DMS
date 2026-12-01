<?php

namespace App\Models\Classroom;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClassroomRunDevice extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'classroom_run_devices';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'run_id' => \App\Models\Classroom\ClassroomRun::class,
        ];
    }
}
