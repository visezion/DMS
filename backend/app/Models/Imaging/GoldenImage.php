<?php

namespace App\Models\Imaging;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A named Windows image (for example "Lab 2 - Windows 11 Education") with numbered versions. */
class GoldenImage extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'golden_images';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    public function versions(): HasMany
    {
        return $this->hasMany(GoldenImageVersion::class)->orderByDesc('version');
    }

    public function latestApproved(): ?GoldenImageVersion
    {
        return $this->versions()->where('status', GoldenImageVersion::STATUS_APPROVED)->first();
    }
}
