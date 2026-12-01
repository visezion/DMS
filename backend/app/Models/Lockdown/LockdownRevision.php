<?php

namespace App\Models\Lockdown;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class LockdownRevision extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'lockdown_revisions';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['config' => 'array'];
    }
}
