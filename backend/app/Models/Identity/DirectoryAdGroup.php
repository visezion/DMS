<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A security group DMS created in OU=DMS Groups of the managed OU. DMS changes the membership of these groups only. */
class DirectoryAdGroup extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'directory_ad_groups';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['privileged' => 'boolean', 'last_seen_at' => 'datetime'];
    }
}
