<?php

namespace App\Models\Patch;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PatchUpdate extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'patch_updates';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'release_date' => 'datetime', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'cve_ids' => 'array'];
    }
}
