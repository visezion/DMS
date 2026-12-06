<?php

namespace App\Models\Imaging;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A file the Imaging module stores: written in resumable chunks, then hashed by the server before anything may use it. */
class ImagingFile extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const KIND_IMAGE = 'image';
    public const KIND_BOOT_WIM = 'boot_wim';
    public const KIND_BOOT_SDI = 'boot_sdi';
    public const KIND_DRIVER_PACK = 'driver_pack';
    public const KINDS = [self::KIND_IMAGE, self::KIND_BOOT_WIM, self::KIND_BOOT_SDI, self::KIND_DRIVER_PACK];

    public const STATUS_UPLOADING = 'uploading';
    public const STATUS_HASHING = 'hashing';
    public const STATUS_READY = 'ready';
    public const STATUS_FAILED = 'failed';

    protected $table = 'imaging_files';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'expected_bytes' => 'integer',
            'received_bytes' => 'integer',
            'chunk_size' => 'integer',
            'chunk_hashes' => 'array',
            'metadata' => 'array',
            'hashed_at' => 'datetime',
        ];
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY;
    }

    /** Upload progress in percent (0 to 100). */
    public function progress(): int
    {
        return $this->expected_bytes > 0 ? (int) min(100, floor($this->received_bytes * 100 / $this->expected_bytes)) : 0;
    }
}
