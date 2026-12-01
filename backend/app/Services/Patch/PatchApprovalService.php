<?php

namespace App\Services\Patch;

use App\Models\Device;
use App\Models\Patch\PatchApproval;
use App\Models\Patch\PatchDeviceUpdate;
use App\Models\Patch\PatchRing;
use App\Models\Patch\PatchUpdate;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Str;

/**
 * Approvals per update (all rings, or one ring) and the automatic approval rules of a ring.
 *
 * A ring-specific decision beats the general one. A declined update is never installed. A ring that does not require approval
 * installs everything that is not declined. Feature updates and drivers are never approved automatically.
 */
class PatchApprovalService
{
    /** Classifications the automatic rule may touch; feature updates and drivers always need a person. */
    public const AUTO_CLASSIFICATIONS = ['security', 'critical', 'rollup', 'update', 'definition'];

    public function __construct(private readonly AuditLogger $audit, private readonly PatchRingService $rings)
    {
    }

    public function decide(PatchUpdate $update, string $decision, ?PatchRing $ring, User $actor, string $actorType, ?string $reason = null): PatchApproval
    {
        PatchRules::assertHuman($actorType, $decision === 'approved' ? 'approve an update' : 'decline an update');
        if (! in_array($decision, ['approved', 'declined'], true)) {
            throw new PatchException('invalid_decision', 'The decision must be approved or declined.');
        }

        return $this->record($update, $decision, $ring, $actor->id, $actor->name ?? 'User', false, $reason);
    }

    private function record(PatchUpdate $update, string $decision, ?PatchRing $ring, ?int $userId, string $label, bool $automatic, ?string $reason): PatchApproval
    {
        PatchApproval::query()->where('patch_update_id', $update->id)->where('ring_id', $ring?->id)->delete();
        $approval = PatchApproval::query()->create([
            'id' => (string) Str::orderedUuid(), 'tenant_id' => $update->tenant_id, 'patch_update_id' => $update->id, 'ring_id' => $ring?->id,
            'decision' => $decision, 'automatic' => $automatic, 'reason' => $reason !== null ? mb_substr($reason, 0, 300) : null,
            'decided_by' => $userId, 'decided_by_label' => mb_substr($label, 0, 190), 'decided_at' => now(),
        ]);
        if ($ring === null) {
            $update->forceFill(['status' => $decision === 'approved' ? 'approved' : 'declined'])->save();
        }
        $this->audit->log('patch.update.'.$decision, 'patch_update', $update->id, null, [
            'kb' => $update->kb, 'ring' => $ring?->name, 'automatic' => $automatic, 'reason' => $reason,
        ], $userId);

        return $approval;
    }

    /** approved | declined | pending for an update in a ring (null ring: only the general decision counts). */
    public function stateFor(PatchUpdate $update, ?PatchRing $ring): string
    {
        $approvals = PatchApproval::query()->where('patch_update_id', $update->id)->get();
        $specific = $ring ? $approvals->firstWhere('ring_id', $ring->id) : null;
        $general = $approvals->first(fn ($a) => $a->ring_id === null);
        $decision = ($specific ?? $general)?->decision;
        if ($decision === 'declined' || $general?->decision === 'declined') {
            return 'declined';
        }
        if ($decision === 'approved') {
            return 'approved';
        }

        return ($ring && ! $ring->requires_approval) ? 'approved' : 'pending';
    }

    /**
     * The updates this device is missing that are approved for its ring.
     *
     * @param  list<string>  $excludeUpdateIds  update_id values to leave out (failed earlier in the same run)
     * @return list<PatchUpdate>
     */
    public function approvedForDevice(Device $device, ?PatchRing $ring = null, array $excludeUpdateIds = []): array
    {
        $ring ??= $this->rings->ringForDevice($device);
        $ids = PatchDeviceUpdate::query()->where('device_id', $device->id)->where('state', 'missing')->pluck('patch_update_id')->all();
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (PatchUpdate::query()->whereIn('id', $ids)->get() as $update) {
            if (in_array($update->update_id, $excludeUpdateIds, true)) {
                continue;
            }
            if ($this->stateFor($update, $ring) === 'approved') {
                $out[] = $update;
            }
        }

        return $out;
    }

    /**
     * Applies the automatic approval rules of every ring. Returns how many approvals were created.
     *
     * For the first ring (lowest order) the update must have been known for `soak_days`. For a later ring the update must have been
     * approved in the previous ring for `soak_days`, installed on at least one device of that ring, and failed on none.
     */
    public function runAutoApprovals(): int
    {
        $rings = $this->rings->rings()->values();
        $created = 0;
        foreach ($rings as $index => $ring) {
            $rule = is_array($ring->auto_approve) ? $ring->auto_approve : [];
            if (empty($rule['enabled'])) {
                continue;
            }
            $previous = $index > 0 ? $rings[$index - 1] : null;
            $soak = max(0, (int) ($rule['soak_days'] ?? 0));
            $classes = array_values(array_intersect((array) ($rule['classifications'] ?? []), self::AUTO_CLASSIFICATIONS));
            $severities = (array) ($rule['severities'] ?? []);
            if ($classes === [] && $severities === []) {
                continue;
            }

            $candidates = PatchUpdate::query()
                ->whereIn('id', PatchDeviceUpdate::query()->where('state', 'missing')->select('patch_update_id'))
                ->whereIn('classification', self::AUTO_CLASSIFICATIONS)
                ->get();
            foreach ($candidates as $update) {
                $matches = in_array($update->classification, $classes, true)
                    || ($update->severity !== null && in_array($update->severity, $severities, true));
                if (! $matches || $this->hasDecision($update, $ring)) {
                    continue;
                }
                if (! $this->soaked($update, $previous, $soak)) {
                    continue;
                }
                $this->record($update, 'approved', $ring, null, 'Auto-approval rule', true,
                    $previous ? "No failures in {$previous->name} for {$soak} day(s)." : "Known for {$soak} day(s).");
                $created++;
            }
        }

        return $created;
    }

    private function hasDecision(PatchUpdate $update, PatchRing $ring): bool
    {
        return PatchApproval::query()->where('patch_update_id', $update->id)->where(function ($q) use ($ring) {
            $q->where('ring_id', $ring->id)->orWhereNull('ring_id');
        })->exists();
    }

    private function soaked(PatchUpdate $update, ?PatchRing $previous, int $soakDays): bool
    {
        if ($previous === null) {
            return $update->first_seen_at !== null && $update->first_seen_at->lte(now()->subDays($soakDays));
        }
        $approval = PatchApproval::query()->where('patch_update_id', $update->id)->where('ring_id', $previous->id)->where('decision', 'approved')->first();
        if (! $approval || $approval->decided_at === null || $approval->decided_at->gt(now()->subDays($soakDays))) {
            return false;
        }
        $deviceIds = $this->rings->deviceIds($previous);
        if ($deviceIds === []) {
            return false;
        }
        $rows = PatchDeviceUpdate::query()->where('patch_update_id', $update->id)->whereIn('device_id', $deviceIds)->get();

        return $rows->contains('state', 'installed') && ! $rows->contains('state', 'failed');
    }
}
