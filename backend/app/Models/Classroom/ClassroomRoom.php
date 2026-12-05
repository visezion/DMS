<?php

namespace App\Models\Classroom;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClassroomRoom extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'classroom_rooms';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['active' => 'boolean', 'capacity' => 'integer'];
    }
}
