<?php

namespace App\Models\Identity;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DirectoryGroupMember extends Model
{
    use HasUuids;

    protected $table = 'directory_group_members';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';
}
