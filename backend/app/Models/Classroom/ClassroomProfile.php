<?php

namespace App\Models\Classroom;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClassroomProfile extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'classroom_profiles';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['allowed_apps' => 'array', 'blocked_apps' => 'array', 'web_domains' => 'array', 'usb_block' => 'boolean', 'exam_mode' => 'boolean', 'block_messaging' => 'boolean', 'enforce_interval_seconds' => 'integer'];
    }
}
