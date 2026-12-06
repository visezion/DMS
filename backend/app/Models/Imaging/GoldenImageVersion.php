<?php

namespace App\Models\Imaging;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a Windows image: a WIM file and the image index inside it. Only an approved, generalized version without an enrolled
 * DMS agent inside (a sealed agent is allowed) may be deployed to other computers; anything else can at most restore the computer it came from.
 */
class GoldenImageVersion extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_RETIRED = 'retired';

    protected $table = 'golden_image_versions';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'wim_index' => 'integer',
            'expanded_bytes' => 'integer',
            'contains_agent' => 'boolean',
            'agent_sealed' => 'boolean',
            'pilot_required' => 'integer',
            'pilot_succeeded' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    public function image(): BelongsTo
    {
        return $this->belongsTo(GoldenImage::class, 'golden_image_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(ImagingFile::class, 'file_id');
    }

    /** Why this version may not be deployed to other computers yet, or null when it may (pilot gate aside). */
    public function fleetBlocker(): ?string
    {
        return match (true) {
            $this->generalized !== 'yes' => 'It is not known to be generalized (sysprep). Only generalized images can be put on other computers.',
            $this->contains_agent === true && $this->agent_sealed !== true => 'An enrolled DMS agent is inside the image: every computer would share its identity. Seal the agent first (Windows images > Sealed agent) or capture through DMS.',
            default => null,
        };
    }

    public function pilotPassed(): bool
    {
        return $this->pilot_succeeded >= $this->pilot_required;
    }
}
