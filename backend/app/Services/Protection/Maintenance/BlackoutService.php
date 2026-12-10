<?php

namespace App\Services\Protection\Maintenance;

use App\Exceptions\ProtectionException;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\ProtectionBlackoutPeriod;
use App\Services\AuditLogger;
use App\Services\Protection\ProtectionTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Blackout periods (for example exam weeks): no maintenance may start or run inside them.
 * A blackout targets all devices, one device or one group; times are absolute UTC instants.
 */
class BlackoutService
{
    public const MAX_SPAN_DAYS = 366;

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /**
     * @param  array<string,mixed>  $data  name, starts_at, ends_at, target_type?, target_id?, reason?, enabled?
     */
    public function create(array $data, ?int $userId): ProtectionBlackoutPeriod
    {
        $normalized = $this->validate($data);

        $blackout = ProtectionBlackoutPeriod::query()->create($normalized + [
            'id' => (string) Str::uuid(),
            'tenant_id' => app(\App\Support\TenantContext::class)->tenantId(),
            'created_by' => $userId,
        ]);

        $this->audit->log('protection.blackout.create', 'protection_blackout', $blackout->id, null, $this->snapshot($blackout), $userId);

        return $blackout;
    }

    /**
     * @param  array<string,mixed>  $data  any subset of the create fields
     */
    public function update(ProtectionBlackoutPeriod $blackout, array $data, ?int $userId): ProtectionBlackoutPeriod
    {
        $before = $this->snapshot($blackout);
        $merged = array_merge([
            'name' => $blackout->name,
            'starts_at' => $blackout->starts_at,
            'ends_at' => $blackout->ends_at,
            'target_type' => $blackout->target_type,
            'target_id' => $blackout->target_id,
            'reason' => $blackout->reason,
            'enabled' => $blackout->enabled,
        ], $data);

        $blackout->forceFill($this->validate($merged))->save();
        $this->audit->log('protection.blackout.update', 'protection_blackout', $blackout->id, $before, $this->snapshot($blackout), $userId);

        return $blackout;
    }

    public function delete(ProtectionBlackoutPeriod $blackout, ?int $userId): void
    {
        $before = $this->snapshot($blackout);
        $blackout->delete();
        $this->audit->log('protection.blackout.delete', 'protection_blackout', $blackout->id, $before, null, $userId);
    }

    /**
     * Enabled blackouts that intersect [$start, $end).
     *
     * @return Collection<int,ProtectionBlackoutPeriod>
     */
    public function overlapping(CarbonInterface $start, CarbonInterface $end): Collection
    {
        return ProtectionBlackoutPeriod::query()
            ->withoutGlobalScopes()
            ->where('enabled', true)
            ->where('starts_at', '<', ProtectionTime::toApp($end))
            ->where('ends_at', '>', ProtectionTime::toApp($start))
            ->get();
    }

    /**
     * The first blackout that applies to the device and intersects the window, or null.
     *
     * @param  list<string>  $deviceGroupIds
     * @param  iterable<ProtectionBlackoutPeriod>|null  $candidates  pre-fetched blackouts (see overlapping())
     */
    public function firstBlocking(CarbonInterface $start, CarbonInterface $end, string $deviceId, array $deviceGroupIds, ?iterable $candidates = null): ?ProtectionBlackoutPeriod
    {
        foreach ($candidates ?? $this->overlapping($start, $end) as $blackout) {
            if ($blackout->starts_at->lt($end) && $blackout->ends_at->gt($start) && self::appliesToDevice($blackout, $deviceId, $deviceGroupIds)) {
                return $blackout;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $deviceGroupIds
     */
    public static function appliesToDevice(ProtectionBlackoutPeriod $blackout, string $deviceId, array $deviceGroupIds): bool
    {
        return match ($blackout->target_type) {
            'all' => true,
            'device' => $blackout->target_id === $deviceId,
            'group' => $blackout->target_id !== null && in_array($blackout->target_id, $deviceGroupIds, true),
            default => false,
        };
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function validate(array $data): array
    {
        $errors = [];

        $name = isset($data['name']) && is_string($data['name']) ? trim($data['name']) : '';
        if ($name === '' || mb_strlen($name) > 160) {
            $errors['name'][] = 'name is required (max 160 characters).';
        }

        $starts = ProtectionTime::parse($data['starts_at'] ?? null);
        $ends = ProtectionTime::parse($data['ends_at'] ?? null);
        if ($starts === null) {
            $errors['starts_at'][] = 'The start time must be a valid ISO-8601 timestamp.';
        }
        if ($ends === null) {
            $errors['ends_at'][] = 'The end time must be a valid ISO-8601 timestamp.';
        }
        if ($starts !== null && $ends !== null) {
            if ($ends->lte($starts)) {
                $errors['ends_at'][] = 'The end time must be after the start time.';
            } elseif ($starts->diffInDays($ends) > self::MAX_SPAN_DAYS) {
                $errors['ends_at'][] = sprintf('A blackout period may not be longer than %d days.', self::MAX_SPAN_DAYS);
            }
        }

        $targetType = (string) ($data['target_type'] ?? 'all');
        $targetId = $data['target_id'] ?? null;
        if (! in_array($targetType, ['all', 'device', 'group'], true)) {
            $errors['target_type'][] = 'target_type must be all, device or group.';
        } elseif ($targetType === 'all') {
            $targetId = null;
        } elseif (! is_string($targetId) || ! Str::isUuid($targetId)) {
            $errors['target_id'][] = 'target_id must be a UUID for device and group targets.';
        } else {
            $exists = $targetType === 'device' ? Device::query()->whereKey($targetId)->exists() : DeviceGroup::query()->whereKey($targetId)->exists();
            if (! $exists) {
                $errors['target_id'][] = 'The selected '.$targetType.' was not found.';
            }
        }

        $reason = $data['reason'] ?? null;
        if ($reason !== null && (! is_string($reason) || mb_strlen($reason) > 500)) {
            $errors['reason'][] = 'reason must be text of at most 500 characters.';
        }

        $enabled = $data['enabled'] ?? true;
        if (! is_bool($enabled)) {
            $errors['enabled'][] = 'enabled must be true or false.';
        }

        if ($errors !== []) {
            throw ProtectionException::validation($errors);
        }

        return [
            'name' => $name,
            'starts_at' => $starts,
            'ends_at' => $ends,
            'target_type' => $targetType,
            'target_id' => $targetId !== null ? strtolower((string) $targetId) : null,
            'reason' => $reason !== null && trim((string) $reason) !== '' ? trim((string) $reason) : null,
            'enabled' => (bool) $enabled,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function snapshot(ProtectionBlackoutPeriod $blackout): array
    {
        return [
            'name' => $blackout->name,
            'starts_at' => ProtectionTime::iso($blackout->starts_at),
            'ends_at' => ProtectionTime::iso($blackout->ends_at),
            'target_type' => $blackout->target_type,
            'target_id' => $blackout->target_id,
            'reason' => $blackout->reason,
            'enabled' => (bool) $blackout->enabled,
        ];
    }
}
