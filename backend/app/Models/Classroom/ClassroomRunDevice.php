<?php

namespace App\Models\Classroom;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClassroomRunDevice extends Model
{
    use HasUuids;

    protected $table = 'classroom_run_devices';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

}
