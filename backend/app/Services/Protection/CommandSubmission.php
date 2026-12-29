<?php

namespace App\Services\Protection;

/**
 * An admin (or AI) intent to run one protection action on a set of devices.
 */
final class CommandSubmission
{
    /**
     * @param  array<string,mixed>  $params  action parameters (validated per action by the service)
     * @param  list<string>  $deviceIds
     * @param  list<string>  $groupIds
     * @param  string  $origin  human | ai | system (ai commands are approval-gated)
     * @param  int|null  $staggerSeconds  spreads delivery: device n becomes deliverable n*stagger seconds later
     * @param  int|null  $waveSize  with $waveGapMinutes: deliver in waves of this many devices, one wave every gap (staged bulk install)
     * @param  string|null  $publicBaseUrl  base URL for artifact links (engine install, maintenance packages)
     * @param  \App\Models\User|null  $confirmedBy  the admin who confirmed this human request with their own password (the caller checked it
     *                                       through ActionConfirmation): an approval-gated action is approved in their name and runs at once
     * @param  array<string,mixed>|null  $maintenanceContext  scheduled maintenance only: execution_id, maintenance_id, schedule_id,
     *                                                       window_start, window_end (links the command to its maintenance execution)
     * @param  string|null  $requireProvider  only `uwf` so far: the request is a Microsoft UWF action, and PCs UWF cannot serve are
     *                                        skipped (server side only; it is not sent to the device)
     */
    public function __construct(
        public readonly string $action,
        public readonly array $params = [],
        public readonly array $deviceIds = [],
        public readonly array $groupIds = [],
        public readonly bool $allDevices = false,
        public readonly ?string $reason = null,
        public readonly string $origin = 'human',
        public readonly ?int $requestedBy = null,
        public readonly ?string $idempotencyKey = null,
        public readonly ?int $expiresInMinutes = null,
        public readonly ?int $staggerSeconds = null,
        public readonly ?string $publicBaseUrl = null,
        public readonly ?array $maintenanceContext = null,
        public readonly ?int $waveSize = null,
        public readonly ?int $waveGapMinutes = null,
        public readonly ?\App\Models\User $confirmedBy = null,
        public readonly ?string $requireProvider = null,
    ) {
    }
}
