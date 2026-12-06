<?php

namespace App\Models\Classroom;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClassroomRoomDevice extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'classroom_room_devices';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'room_id' => \App\Models\Classroom\ClassroomRoom::class,
        ];
    }
}
