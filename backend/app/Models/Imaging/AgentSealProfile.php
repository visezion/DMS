<?php

namespace App\Models\Imaging;

use App\Models\Concerns\BelongsToTenant;
use App\Models\DeviceGroup;
use App\Models\EnrollmentToken;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A sealed-agent profile: the image enrolment token a sealed DMS agent in a golden image carries (multi-use, scoped to one group, with
 * an expiry), and what happens when a PC made from the image enrols (domain join, keep the record of a PC that was there before).
 */
class AgentSealProfile extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'agent_seal_profiles';
    protected $guarded = [];
    protected $hidden = ['token_encrypted'];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'token_encrypted' => 'encrypted',
            'max_uses' => 'integer',
            'domain_join' => 'boolean',
            'reuse_records' => 'boolean',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(EnrollmentToken::class, 'enrollment_token_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(DeviceGroup::class, 'group_id');
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture() && ($this->token?->use_count ?? 0) < $this->max_uses;
    }

    public function state(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'revoked',
            $this->expires_at->isPast() => 'expired',
            ($this->token?->use_count ?? 0) >= $this->max_uses => 'used up',
            default => 'active',
        };
    }
}
