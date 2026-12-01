<?php

namespace App\Models\Classroom;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClassroomRoomDevice extends Model
{
    use HasUuids;

    protected $table = 'classroom_room_devices';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

}
