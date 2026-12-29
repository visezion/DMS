<?php

namespace App\Support\Protection;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\User;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionStatus;

/**
 * Executes one operator operation through ProtectionCommandService and condenses the outcome for the page.
 * Every command still goes through the same service as the REST API: this class only decides what to submit.
 */
final class ActionRunner
{
    public function __construct(private readonly ProtectionCommandService $commands)
    {
    }

    /**
     * @param  list<string>  $deviceIds
     * @param  array<string,mixed>  $params  see UiOperations::params()
     * @param  array{expires_in_minutes?:mixed,stagger_seconds?:mixed,public_base_url?:mixed}  $delivery
     * @param  string|null  $groupId  when the request is "every member of this group", the group is the target of the submission
     * @param  bool  $confirmed  the caller checked the admin's own password (ActionConfirmation): approval-gated actions run at once
     * @return array<string,mixed>  the BatchFlash array
     */
    public function run(UiOperation $op, array $deviceIds, array $params, ?string $reason, User $user, array $delivery = [], ?string $idempotencyKey = null, ?string $groupId = null, bool $confirmed = false): array
    {
        if ($op->key === 'maintenance_cancel') {
            return $this->cancelMaintenance($op, $deviceIds, $reason, $user, $delivery, $idempotencyKey);
        }

        return BatchFlash::from($op, [$this->submit($op, $deviceIds, $params, $reason, $user, $delivery, $idempotencyKey, $groupId, $confirmed)]);
    }

    /**
     * @param  list<string>  $deviceIds
     * @param  array<string,mixed>  $params
     * @param  array<string,mixed>  $delivery
     */
    private function submit(UiOperation $op, array $deviceIds, array $params, ?string $reason, User $user, array $delivery, ?string $idempotencyKey, ?string $groupId = null, bool $confirmed = false): \App\Services\Protection\CommandBatchResult
    {
        return $this->commands->submit(new CommandSubmission(
            action: $op->action,
            params: $params,
            deviceIds: $groupId !== null ? [] : $deviceIds,
            groupIds: $groupId !== null ? [$groupId] : [],
            reason: $reason,
            origin: 'human',
            requestedBy: $user->id,
            idempotencyKey: $idempotencyKey,
            expiresInMinutes: self::nullableInt($delivery['expires_in_minutes'] ?? null),
            staggerSeconds: self::nullableInt($delivery['stagger_seconds'] ?? null),
            publicBaseUrl: is_string($delivery['public_base_url'] ?? null) && trim($delivery['public_base_url']) !== '' ? trim($delivery['public_base_url']) : null,
            waveSize: self::nullableInt($delivery['wave_size'] ?? null),
            waveGapMinutes: self::nullableInt($delivery['wave_gap_minutes'] ?? null),
            confirmedBy: $confirmed ? $user : null,
            requireProvider: $op->provider,
        ));
    }

    /**
     * Every device has its own maintenance id, and a command carries one id for all its targets, so devices are grouped
     * by the maintenance session they report. Devices that report none are skipped (and told so).
     *
     * @param  list<string>  $deviceIds
     * @param  array<string,mixed>  $delivery
     * @return array<string,mixed>
     */
    private function cancelMaintenance(UiOperation $op, array $deviceIds, ?string $reason, User $user, array $delivery, ?string $idempotencyKey): array
    {
        $byMaintenance = [];
        $withSession = [];
        $states = DeviceProtectionState::query()->whereIn('device_id', $deviceIds)->get(['device_id', 'maintenance']);
        foreach ($states as $state) {
            $maintenance = is_array($state->maintenance) ? $state->maintenance : [];
            $id = $maintenance['id'] ?? null;
            $phase = $maintenance['phase'] ?? null;
            if (! is_string($id) || $id === '' || in_array($phase, ProtectionStatus::MAINTENANCE_FINAL_PHASES, true)) {
                continue;
            }
            $byMaintenance[strtolower($id)][] = (string) $state->device_id;
            $withSession[(string) $state->device_id] = true;
        }

        $skipped = [];
        $without = array_values(array_filter($deviceIds, fn (string $id) => ! isset($withSession[$id])));
        if ($without !== []) {
            $hostnames = Device::query()->whereIn('id', $without)->pluck('hostname', 'id');
            foreach ($without as $id) {
                $skipped[] = ['device_id' => $id, 'hostname' => $hostnames[$id] ?? null, 'code' => 'no_active_maintenance', 'reason' => 'The device does not report a running maintenance session.'];
            }
        }

        $results = [];
        foreach ($byMaintenance as $maintenanceId => $ids) {
            $results[] = $this->submit($op, $ids, ['maintenance_id' => $maintenanceId], $reason, $user, $delivery, $idempotencyKey !== null ? $idempotencyKey.':'.substr($maintenanceId, 0, 8) : null);
        }

        return BatchFlash::from($op, $results, $skipped);
    }

    private static function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) && $value !== '' ? (int) $value : null;
    }
}
