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
            'wake_relay' => 'boolean',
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

    /**
     * The status pages show: pending and quarantined as stored, otherwise online only while the last check-in is more recent than
     * jobs.online_window_minutes (default 2). Some pages showed the stored column, which stays "online" after a PC goes away.
     */
    public function presence(): string
    {
        return self::presenceOf($this->status, $this->last_seen_at);
    }

    /** The same for a plain row (a page that reads devices with the query builder gets stdClass rows, not models). */
    public static function presenceOf(?string $status, mixed $lastSeenAt): string
    {
        $stored = strtolower((string) ($status ?? 'offline'));
        if (in_array($stored, ['pending', 'quarantined'], true)) {
            return $stored;
        }
        $lastSeen = $lastSeenAt === null || $lastSeenAt === '' ? null : \Illuminate\Support\Carbon::parse($lastSeenAt);

        return $lastSeen !== null && $lastSeen->gt(now()->subMinutes(self::onlineWindowMinutes())) ? 'online' : 'offline';
    }

    public static function onlineWindowMinutes(): int
    {
        // Read once per request (a list page asks for every device).
        return once(fn (): int => max(1, (int) (ControlPlaneSetting::query()->find('jobs.online_window_minutes')?->value['value'] ?? 2)));
    }
}
