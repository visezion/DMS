<?php

namespace App\Models\Imaging;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Device;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One re-image (or capture) of one PC. Deploy: queued -> staging -> staged -> arming -> armed -> enrolled -> done (or failed,
 * cancelled, stalled). Capture: queued -> arming -> armed -> enrolled -> uploading -> done.
 */
class ImageDeployment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const QUEUED = 'queued';
    public const STAGING = 'staging';
    public const STAGED = 'staged';
    public const ARMING = 'arming';
    public const ARMED = 'armed';
    public const ENROLLED = 'enrolled';
    public const UPLOADING = 'uploading';
    public const DONE = 'done';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
    public const STALLED = 'stalled';

    /** States in which the PC is somewhere in the process (one at a time per PC). */
    public const ACTIVE = [self::QUEUED, self::STAGING, self::STAGED, self::ARMING, self::ARMED, self::ENROLLED, self::UPLOADING];

    /** States from which the request can still be withdrawn without touching the PC's disk. */
    public const CANCELLABLE = [self::QUEUED, self::STAGING, self::STAGED, self::ARMING, self::ARMED];
    /** States DMS cannot withdraw on the PC but an admin may close (the PC is back, or it never came back). */
    public const CLOSABLE = [self::ENROLLED, self::UPLOADING, self::STALLED];

    protected $table = 'image_deployments';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'pilot' => 'boolean',
            'domain_join' => 'boolean',
            'options' => 'array',
            'result' => 'array',
            'scheduled_at' => 'datetime',
            'personalize_fetched_at' => 'datetime',
            'staged_at' => 'datetime',
            'armed_at' => 'datetime',
            'enrolled_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(GoldenImageVersion::class, 'golden_image_version_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** The baseline id the engine stores the image under on the PC (stable per version, so a retry reuses the download). */
    public static function baselineId(string $versionId): string
    {
        return 'img-'.substr(str_replace('-', '', $versionId), 0, 24);
    }
}
