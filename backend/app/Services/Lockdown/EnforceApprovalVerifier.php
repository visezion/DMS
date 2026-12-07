<?php

namespace App\Services\Lockdown;

use App\Models\Lockdown\LockdownApproval;

/**
 * Checks that the `approval` object of an enforce rule is one this server recorded: approved by a human, for exactly this content, and not too old.
 */
class EnforceApprovalVerifier
{
    /**
     * @param  array<string,mixed>  $config
     */
    public function problem(array $config): ?string
    {
        $approval = $config['approval'] ?? null;
        if (! is_array($approval) || trim((string) ($approval['approval_id'] ?? '')) === '') {
            return 'Enforce mode needs an approval recorded by DMS. Use Application control > Policies > Enforce.';
        }
        if (strtolower((string) ($approval['approver_type'] ?? '')) !== 'human') {
            return 'Only a human approval is accepted for enforce mode (approver_type must be "human").';
        }

        $record = LockdownApproval::query()->where('display_id', (string) $approval['approval_id'])->first();
        if ($record === null || $record->status !== 'approved') {
            return 'The approval "'.$this->clip((string) $approval['approval_id']).'" is not an approved request recorded in DMS.';
        }
        if ($record->approver_type !== 'human' || $record->requested_actor_type !== 'human') {
            return 'The approval was not made by a human, so it cannot enable enforce mode.';
        }
        if (! hash_equals((string) $record->config_sha256, LockdownConfig::hash($config))) {
            return 'The approval was given for different content (files, paths, mode or revision changed). Ask for a new approval.';
        }
        $maxDays = (int) config('lockdown.approval_max_age_days', 30);
        if ($record->decided_at === null || $record->decided_at->lt(now()->subDays($maxDays))) {
            return 'The approval is older than '.$maxDays.' days. Ask for a new approval.';
        }

        return null;
    }

    private function clip(string $text): string
    {
        return mb_strlen($text) > 40 ? mb_substr($text, 0, 40).'...' : $text;
    }
}
