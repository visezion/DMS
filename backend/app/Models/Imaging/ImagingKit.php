<?php

namespace App\Models\Imaging;

use App\Models\Concerns\BelongsToTenant;
use App\Models\EnrollmentToken;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A USB imaging kit: an approved version, the group new PCs join, their name pattern and a multi-use enrolment token. */
class ImagingKit extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'imaging_kits';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['unattended_wipe' => 'boolean', 'domain_join' => 'boolean', 'max_uses' => 'integer', 'enrolled_count' => 'integer', 'next_number' => 'integer', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(GoldenImageVersion::class, 'golden_image_version_id');
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(EnrollmentToken::class, 'enrollment_token_id');
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
