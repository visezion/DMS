<?php

namespace App\Models\Classroom;

use Illuminate\Database\Eloquent\Model;

class ClassroomDeviceState extends Model
{
    protected $table = 'classroom_device_state';
    protected $primaryKey = 'device_id';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['users' => 'array', 'locked' => 'boolean', 'profile_active' => 'boolean', 'helper_installed' => 'boolean', 'reported_at' => 'datetime'];
    }
}
