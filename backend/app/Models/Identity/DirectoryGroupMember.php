<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DirectoryGroupMember extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'directory_group_members';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'group_id' => \App\Models\Identity\DirectoryGroup::class,
        ];
    }
}
