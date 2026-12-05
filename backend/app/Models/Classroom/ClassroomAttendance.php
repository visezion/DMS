<?php

namespace App\Models\Classroom;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClassroomAttendance extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'classroom_attendance';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
            'room_id' => \App\Models\Classroom\ClassroomRoom::class,
        ];
    }
}
