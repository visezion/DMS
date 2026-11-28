<?php

namespace App\Services\Protection;

use App\Models\ControlPlaneSetting;

/**
 * Workstation Protection settings, stored in the existing control-plane settings table
 * (so tenant scoping, `{"value": ...}` encoding and caching behaviour are unchanged).
 */
class ProtectionSettings
{
    public const KEY_OFFLINE_AFTER_MINUTES = 'protection.offline_after_minutes';
    public const KEY_COMMAND_EXPIRY_MINUTES = 'protection.commands.default_expiry_minutes';
    public const KEY_MAX_MAINTENANCE_CONCURRENCY = 'protection.maintenance.max_concurrency';
    public const KEY_REQUIRE_DISTINCT_APPROVER = 'protection.approvals.require_distinct_approver';
    public const KEY_RECOVERY_MAX_CODES_PER_HOUR = 'protection.recovery.max_codes_per_device_per_hour';
    public const KEY_EVENT_RETENTION_DAYS = 'protection.events.retention_days';
    public const KEY_LOCAL_PASSWORD = 'protection.local_password';
    public const KEY_ARTIFACT_BASE_URL = 'protection.artifact_base_url';

    /**
     * key => [default, min, max]. Booleans have no bounds.
     *
     * @var array<string,array{0:int|bool,1:?int,2:?int}>
     */
    public const DEFINITIONS = [
        self::KEY_OFFLINE_AFTER_MINUTES => [15, 1, 1440],
        self::KEY_COMMAND_EXPIRY_MINUTES => [60, 5, 10080],
        self::KEY_MAX_MAINTENANCE_CONCURRENCY => [20, 1, 500],
        self::KEY_REQUIRE_DISTINCT_APPROVER => [false, null, null],
        self::KEY_RECOVERY_MAX_CODES_PER_HOUR => [10, 1, 100],
        self::KEY_EVENT_RETENTION_DAYS => [365, 7, 3650],
    ];

    public function offlineAfterMinutes(): int
    {
        return $this->int(self::KEY_OFFLINE_AFTER_MINUTES);
    }

    public function defaultCommandExpiryMinutes(): int
    {
        return $this->int(self::KEY_COMMAND_EXPIRY_MINUTES);
    }

    public function maxMaintenanceConcurrency(): int
    {
        return $this->int(self::KEY_MAX_MAINTENANCE_CONCURRENCY);
    }

    public function requireDistinctApprover(): bool
    {
        return (bool) $this->read(self::KEY_REQUIRE_DISTINCT_APPROVER, false);
    }

    public function recoveryMaxCodesPerDevicePerHour(): int
    {
        return $this->int(self::KEY_RECOVERY_MAX_CODES_PER_HOUR);
    }

    public function eventRetentionDays(): int
    {
        return $this->int(self::KEY_EVENT_RETENTION_DAYS);
    }

    /**
     * Base URL used for artifact links when no request context exists (scheduler); null = APP_URL.
     */
    public function artifactBaseUrl(): ?string
    {
        $value = $this->read(self::KEY_ARTIFACT_BASE_URL, null);

        return is_string($value) && trim($value) !== '' ? rtrim(trim($value), '/') : null;
    }

    /**
     * @return array<string,mixed>
     */
    public function all(): array
    {
        return [
            'offline_after_minutes' => $this->offlineAfterMinutes(),
            'default_command_expiry_minutes' => $this->defaultCommandExpiryMinutes(),
            'max_maintenance_concurrency' => $this->maxMaintenanceConcurrency(),
            'require_distinct_approver' => $this->requireDistinctApprover(),
            'recovery_max_codes_per_device_per_hour' => $this->recoveryMaxCodesPerDevicePerHour(),
            'event_retention_days' => $this->eventRetentionDays(),
            'artifact_base_url' => $this->artifactBaseUrl(),
            'local_password' => $this->localPasswordMeta(),
        ];
    }

    /**
     * Maps API field names to setting keys.
     *
     * @return array<string,string>
     */
    public static function apiFields(): array
    {
        return [
            'offline_after_minutes' => self::KEY_OFFLINE_AFTER_MINUTES,
            'default_command_expiry_minutes' => self::KEY_COMMAND_EXPIRY_MINUTES,
            'max_maintenance_concurrency' => self::KEY_MAX_MAINTENANCE_CONCURRENCY,
            'require_distinct_approver' => self::KEY_REQUIRE_DISTINCT_APPROVER,
            'recovery_max_codes_per_device_per_hour' => self::KEY_RECOVERY_MAX_CODES_PER_HOUR,
            'event_retention_days' => self::KEY_EVENT_RETENTION_DAYS,
        ];
    }

    /**
     * @param  array<string,mixed>  $values  API field name => value (already validated)
     * @return array<string,array{from:mixed,to:mixed}> changed settings (for auditing)
     */
    public function update(array $values, ?int $userId): array
    {
        $changes = [];
        foreach (self::apiFields() as $field => $key) {
            if (! array_key_exists($field, $values)) {
                continue;
            }

            [$default, $min, $max] = self::DEFINITIONS[$key];
            $new = is_bool($default) ? (bool) $values[$field] : max((int) $min, min((int) $max, (int) $values[$field]));
            $old = is_bool($default) ? (bool) $this->read($key, $default) : $this->int($key);

            if ($old !== $new) {
                $this->write($key, $new, $userId);
                $changes[$field] = ['from' => $old, 'to' => $new];
            }
        }

        if (array_key_exists('artifact_base_url', $values)) {
            $new = $values['artifact_base_url'] === null || trim((string) $values['artifact_base_url']) === ''
                ? null
                : rtrim(trim((string) $values['artifact_base_url']), '/');
            $old = $this->artifactBaseUrl();
            if ($old !== $new) {
                $this->write(self::KEY_ARTIFACT_BASE_URL, $new, $userId);
                $changes['artifact_base_url'] = ['from' => $old, 'to' => $new];
            }
        }

        return $changes;
    }

    /**
     * @return array{configured:bool,iterations:?int,set_at:?string,set_by:?int}
     */
    public function localPasswordMeta(): array
    {
        $record = $this->localPasswordRecord();

        return [
            'configured' => $record !== null,
            'iterations' => $record['iterations'] ?? null,
            // Same UTC "Z" format as every other timestamp of the protection API.
            'set_at' => ProtectionTime::iso($record['set_at'] ?? null),
            'set_by' => $record['set_by'] ?? null,
        ];
    }

    /**
     * @return array{hash:string,iterations:int,set_at:string,set_by:?int}|null
     */
    public function localPasswordRecord(): ?array
    {
        $value = $this->read(self::KEY_LOCAL_PASSWORD, null);
        if (! is_array($value) || ! is_string($value['hash'] ?? null) || $value['hash'] === '') {
            return null;
        }

        return [
            'hash' => $value['hash'],
            'iterations' => (int) ($value['iterations'] ?? 0),
            'set_at' => (string) ($value['set_at'] ?? ''),
            'set_by' => isset($value['set_by']) ? (int) $value['set_by'] : null,
        ];
    }

    public function storeLocalPasswordHash(string $hash, int $iterations, ?int $userId): void
    {
        $this->write(self::KEY_LOCAL_PASSWORD, [
            'hash' => $hash,
            'iterations' => $iterations,
            'set_at' => now()->toIso8601String(),
            'set_by' => $userId,
        ], $userId);
    }

    public function clearLocalPassword(?int $userId): void
    {
        $this->write(self::KEY_LOCAL_PASSWORD, null, $userId);
    }

    private function int(string $key): int
    {
        [$default, $min, $max] = self::DEFINITIONS[$key];
        $value = $this->read($key, $default);
        if (! is_numeric($value)) {
            return (int) $default;
        }

        return max((int) $min, min((int) $max, (int) $value));
    }

    private function read(string $key, mixed $default): mixed
    {
        $setting = ControlPlaneSetting::query()->find($key);
        if (! $setting || ! is_array($setting->value)) {
            return $default;
        }

        return $setting->value['value'] ?? $default;
    }

    private function write(string $key, mixed $value, ?int $userId): void
    {
        ControlPlaneSetting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => ['value' => $value], 'updated_by' => $userId]
        );
    }
}
