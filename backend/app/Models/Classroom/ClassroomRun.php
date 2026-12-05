<?php

namespace App\Models\Classroom;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClassroomRun extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'classroom_runs';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'started_at' => 'datetime', 'ended_at' => 'datetime', 'exam_mode' => 'boolean'];
    }
}
