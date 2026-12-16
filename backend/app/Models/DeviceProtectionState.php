<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\NormalizesDatesToAppTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceProtectionState extends Model
{
    use BelongsToTenant;
    use HasUuids;
    use NormalizesDatesToAppTimezone;

    protected $table = 'device_protection_states';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    /**
     * Never serialise recovery material, even by accident (toArray/toJson/API resources).
     *
     * @var list<string>
     */
    protected $hidden = [
        'recovery_secret_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'engine_installed' => 'boolean',
            'engine_reachable' => 'boolean',
            'protection_capable' => 'boolean',
            'restart_required' => 'boolean',
            'has_critical_error' => 'boolean',
            'providers' => 'array',
            'pending' => 'array',
            'maintenance' => 'array',
            'volumes' => 'array',
            'overlay' => 'array',
            'exclusions' => 'array',
            'persistent_spaces' => 'array',
            'boot' => 'array',
            'compatibility' => 'array',
            'errors' => 'array',
            'desired_config' => 'array',
            'overlay_used_mb' => 'float',
            'overlay_max_mb' => 'float',
            'thaw_restarts_remaining' => 'integer',
            'state_revision' => 'integer',
            'collected_at' => 'datetime',
            'reported_at' => 'datetime',
            'recovery_key_received_at' => 'datetime',
            'engine_problem_since' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function hasRecoveryKey(): bool
    {
        return is_string($this->recovery_key_id) && $this->recovery_key_id !== ''
            && is_string($this->recovery_secret_encrypted) && $this->recovery_secret_encrypted !== '';
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
        ];
    }
}
