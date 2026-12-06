<?php

namespace App\Support\Protection;

use App\Models\Device;
use App\Models\ProtectionCommand;
use App\Services\Protection\CommandBatchResult;

/**
 * Condenses the CommandBatchResult(s) of one operator request into the small, session-safe array the pages flash:
 * how many commands were created, which were duplicates, which devices were skipped and why, and whether an approval
 * is pending. Lists are capped so a 5000-device request cannot bloat the session.
 */
final class BatchFlash
{
    public const MAX_LISTED = 25;

    /**
     * @param  list<CommandBatchResult>  $results
     * @param  list<array{device_id:string,hostname:?string,code:string,reason:string}>  $extraSkipped  devices skipped before any submission
     * @return array<string,mixed>
     */
    public static function from(UiOperation $op, array $results, array $extraSkipped = []): array
    {
        $requested = count($extraSkipped);
        $created = 0;
        $duplicates = 0;
        $skipped = $extraSkipped;
        $batchIds = [];
        $approvalIds = [];
        $pending = false;
        $failedCommands = [];

        foreach ($results as $result) {
            $requested += $result->requestedDevices;
            $created += count($result->createdIds);
            $duplicates += count($result->duplicateIds);
            array_push($skipped, ...$result->skipped);

            if ($result->batchId !== null) {
                $batchIds[$result->batchId] = $result->batchId;
            }
            if ($result->approval !== null) {
                $approvalIds[$result->approval->id] = $result->approval->id;
                $pending = $pending || $result->pendingApproval();
            }
            foreach ($result->commands as $command) {
                if ($command->status === ProtectionCommand::STATUS_FAILED && in_array($command->id, $result->createdIds, true)) {
                    $failedCommands[] = $command;
                }
            }
        }

        $hostnames = $failedCommands === []
            ? collect()
            : Device::query()->whereIn('id', array_map(fn (ProtectionCommand $c) => $c->device_id, array_slice($failedCommands, 0, self::MAX_LISTED)))->pluck('hostname', 'id');

        return [
            'op' => $op->key,
            'label' => $op->label,
            'action' => $op->action,
            'status' => $pending ? 'pending_approval' : ($created > 0 ? 'queued' : 'unchanged'),
            'summary' => ['requested' => $requested, 'created' => $created, 'duplicates' => $duplicates, 'skipped' => count($skipped)],
            'batch_ids' => array_values($batchIds),
            'approval_ids' => array_values($approvalIds),
            'skipped' => array_map(
                fn (array $s) => ['hostname' => $s['hostname'] ?? null, 'code' => (string) $s['code'], 'reason' => (string) $s['reason']],
                array_slice($skipped, 0, self::MAX_LISTED)
            ),
            'skipped_more' => max(0, count($skipped) - self::MAX_LISTED),
            'failed' => array_map(
                fn (ProtectionCommand $c) => [
                    'hostname' => $hostnames[$c->device_id] ?? null,
                    'code' => (string) $c->error_code,
                    'message' => (string) (data_get($c->result_summary, 'message') ?? ProtectionFormat::errorHint($c->error_code) ?? ''),
                ],
                array_slice($failedCommands, 0, self::MAX_LISTED)
            ),
            'failed_more' => max(0, count($failedCommands) - self::MAX_LISTED),
        ];
    }
}
