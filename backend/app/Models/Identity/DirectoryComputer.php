<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A computer object; device_id links it to an enrolled DMS device. */
class DirectoryComputer extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'directory_computers';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['custom_attributes' => 'array', 'state_changed_at' => 'datetime', 'last_synced_at' => 'datetime'];
    }
}
