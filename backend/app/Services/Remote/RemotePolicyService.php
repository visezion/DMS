<?php

namespace App\Services\Remote;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Remote\RemotePolicy;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Which rules apply to a computer: the policy of each group it belongs to, otherwise the default policy, otherwise the safest
 * built-in rule (ask the person at the PC, no approval, 60 minutes). With several groups the strictest mode, any approval
 * requirement and the shortest time win.
 */
class RemotePolicyService
{
    public const FALLBACK = ['mode' => 'consent_required', 'require_approval' => false, 'max_minutes' => 60, 'consent_timeout_seconds' => 60];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /**
     * @return array{mode:string,require_approval:bool,max_minutes:int,consent_timeout_seconds:int,source:string}
     */
    public function effectiveFor(Device $device): array
    {
        $groupIds = DB::table('device_group_memberships')->where('device_id', $device->id)->pluck('device_group_id')->all();
        $policies = $groupIds === [] ? collect() : RemotePolicy::query()->whereIn('device_group_id', $groupIds)->get();
        $source = 'group';
        if ($policies->isEmpty()) {
            $default = RemotePolicy::query()->whereNull('device_group_id')->first();
            $policies = $default ? collect([$default]) : collect();
            $source = $default ? 'default' : 'built-in';
        }
        if ($policies->isEmpty()) {
            return self::FALLBACK + ['source' => 'built-in'];
        }
        $mode = 'unattended_allowed';
        $approval = false;
        $max = 1440;
        $timeout = 300;
        foreach ($policies as $p) {
            $mode = RemoteRules::stricter($mode, (string) $p->mode);
            $approval = $approval || (bool) $p->require_approval;
            $max = min($max, (int) $p->max_minutes);
            $timeout = min($timeout, (int) $p->consent_timeout_seconds);
        }

        return ['mode' => $mode, 'require_approval' => $approval, 'max_minutes' => max(5, $max), 'consent_timeout_seconds' => max(10, $timeout), 'source' => $source];
    }

    /**
     * @param  array<string,mixed>  $input  mode, require_approval, max_minutes, consent_timeout_seconds
     */
    public function save(?string $groupId, array $input, ?int $userId): RemotePolicy
    {
        $mode = (string) ($input['mode'] ?? 'consent_required');
        if (! isset(RemoteRules::MODES[$mode])) {
            throw new RemoteException('policy_mode', 'Choose one of the listed rules.');
        }
        if ($groupId !== null && DeviceGroup::query()->find($groupId) === null) {
            throw new RemoteException('policy_group', 'That group does not exist.', 404);
        }
        $values = [
            'mode' => $mode,
            'require_approval' => (bool) ($input['require_approval'] ?? false),
            'max_minutes' => max(5, min(1440, (int) ($input['max_minutes'] ?? 60))),
            'consent_timeout_seconds' => max(10, min(300, (int) ($input['consent_timeout_seconds'] ?? 60))),
        ];
        $existing = RemotePolicy::query()->when($groupId === null, fn ($q) => $q->whereNull('device_group_id'), fn ($q) => $q->where('device_group_id', $groupId))->first();
        $before = $existing?->only(array_keys($values));
        if ($existing) {
            $existing->update($values);
            $policy = $existing;
        } else {
            $policy = RemotePolicy::query()->create(['id' => (string) Str::uuid(), 'device_group_id' => $groupId] + $values);
        }
        $this->audit->log('remote.policy.updated', 'remote_policy', (string) $policy->id, $before, $values + ['group_id' => $groupId], $userId);

        return $policy;
    }

    public function delete(RemotePolicy $policy, ?int $userId): void
    {
        $before = $policy->only(['device_group_id', 'mode', 'require_approval', 'max_minutes']);
        $id = (string) $policy->id;
        $policy->delete();
        $this->audit->log('remote.policy.deleted', 'remote_policy', $id, $before, null, $userId);
    }
}
