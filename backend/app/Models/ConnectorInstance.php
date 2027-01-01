<?php

namespace App\Models;

use App\Casts\TolerantEncryptedArray;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One configured connector. `secrets` is encrypted with APP_KEY and hidden from every serialisation; use
 * App\Services\Integrations\ConnectorManager to read or change it.
 */
class ConnectorInstance extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const STATE_UNCONFIGURED = 'unconfigured';
    public const STATE_ENABLED = 'enabled';
    public const STATE_DEGRADED = 'degraded';
    public const STATE_DISABLED = 'disabled';

    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';
    protected $hidden = ['secrets'];

    /** The state as words for a page ("degraded" is shown as "Partly working": the last check or delivery failed). */
    public static function stateLabel(?string $state): string
    {
        return match ($state) {
            self::STATE_ENABLED => 'Enabled',
            self::STATE_DEGRADED => 'Partly working',
            self::STATE_DISABLED => 'Disabled',
            self::STATE_UNCONFIGURED => 'Not configured',
            default => (string) $state,
        };
    }

    /** The oldest enabled instance of a connector, e.g. the Samba AD connection Group Policy works on. */
    public static function firstEnabled(string $connector): ?self
    {
        return static::query()->where('connector', $connector)->where('enabled', true)->orderBy('created_at')->first();
    }

    protected function casts(): array
    {
        return [
            'config' => 'array',
            // Encrypted like encrypted:array, but a value the current key cannot decrypt reads as empty instead of a 500.
            'secrets' => TolerantEncryptedArray::class,
            'enabled' => 'boolean',
            'last_checked_at' => 'datetime',
            'last_ok_at' => 'datetime',
            'next_check_at' => 'datetime',
            'circuit_open_until' => 'datetime',
        ];
    }

    public function circuitOpen(): bool
    {
        return $this->circuit_open_until !== null && $this->circuit_open_until->isFuture();
    }

    /** NULL tenant = platform-level row (shared release / platform key / platform connector). */
    public function tenantAllowsPlatformRows(): bool
    {
        return true;
    }
}
