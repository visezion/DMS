<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A membership DMS added to one of its groups. Only these are ever removed by DMS; members someone else added stay. */
class DirectoryAdGroupMember extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'directory_ad_group_members';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['added_at' => 'datetime'];
    }
}
