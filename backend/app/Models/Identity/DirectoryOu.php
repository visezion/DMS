<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;


class DirectoryOu extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'directory_ous';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [];
    }
}
