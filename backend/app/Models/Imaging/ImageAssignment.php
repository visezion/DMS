<?php

namespace App\Models\Imaging;

use App\Models\Concerns\BelongsToTenant;
use App\Models\DeviceGroup;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The image a group (lab) should run; with auto_replace, DMS re-images the PCs that run something else in a weekly or daily window. */
class ImageAssignment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'image_assignments';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['auto_replace' => 'boolean', 'replace_weekday' => 'integer', 'wave_size' => 'integer', 'last_run_at' => 'datetime'];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(DeviceGroup::class, 'group_id');
    }

    public function image(): BelongsTo
    {
        return $this->belongsTo(GoldenImage::class, 'golden_image_id');
    }

    public function pinnedVersion(): BelongsTo
    {
        return $this->belongsTo(GoldenImageVersion::class, 'pinned_version_id');
    }
}
