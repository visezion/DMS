<?php

namespace App\Models\Imaging;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A WinPE the organisation built with its own Windows ADK (boot.wim + boot.sdi). DMS never ships WinPE itself. */
class BootEnvironment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_RETIRED = 'retired';

    protected $table = 'boot_environments';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['drivers' => 'array'];
    }

    public function wimFile(): BelongsTo
    {
        return $this->belongsTo(ImagingFile::class, 'wim_file_id');
    }

    public function sdiFile(): BelongsTo
    {
        return $this->belongsTo(ImagingFile::class, 'sdi_file_id');
    }
}
