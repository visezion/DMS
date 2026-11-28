<?php

namespace App\Services\Protection;

use App\Models\ApprovalRequest;
use App\Models\ProtectionCommand;

/**
 * Outcome of ProtectionCommandService::submit().
 */
final class CommandBatchResult
{
    /**
     * @param  ?string  $batchId  the batch that holds the newly created commands; for a request that created nothing
     *                            (an idempotent replay) the batch the returned commands already belong to, or null
     *                            when they belong to several batches or there are none (everything skipped)
     * @param  list<ProtectionCommand>  $commands  every command that now represents the request (new and existing)
     * @param  list<string>  $createdIds
     * @param  list<string>  $duplicateIds  existing commands returned instead of creating new ones
     * @param  list<array{device_id:string,hostname:?string,code:string,reason:string}>  $skipped
     */
    public function __construct(
        public readonly ?string $batchId,
        public readonly array $commands,
        public readonly array $createdIds,
        public readonly array $duplicateIds,
        public readonly array $skipped,
        public readonly ?ApprovalRequest $approval,
        public readonly int $requestedDevices,
    ) {
    }

    public function createdCount(): int
    {
        return count($this->createdIds);
    }

    public function pendingApproval(): bool
    {
        return $this->approval !== null && $this->approval->status === 'pending';
    }

    /**
     * @return array<string,int>
     */
    public function summary(): array
    {
        return [
            'requested' => $this->requestedDevices,
            'created' => count($this->createdIds),
            'duplicates' => count($this->duplicateIds),
            'skipped' => count($this->skipped),
        ];
    }
}
