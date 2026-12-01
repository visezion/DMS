<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Device extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasUuids;

    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'last_seen_at' => 'datetime',
            'last_seen_via_relay_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function autonomousDecisions(): HasMany
    {
        return $this->hasMany(AutonomousDecision::class, 'device_id');
    }

    public function protectionState(): HasOne
    {
        return $this->hasOne(DeviceProtectionState::class, 'device_id');
    }

    public function protectionEvents(): HasMany
    {
        return $this->hasMany(ProtectionEvent::class, 'device_id');
    }

    public function protectionCommands(): HasMany
    {
        return $this->hasMany(ProtectionCommand::class, 'device_id');
    }
}
