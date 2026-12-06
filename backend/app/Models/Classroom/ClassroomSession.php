<?php

namespace App\Models\Classroom;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClassroomSession extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'classroom_sessions';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['first_starts_at' => 'datetime', 'recurrence_until' => 'date', 'duration_minutes' => 'integer'];
    }
}
