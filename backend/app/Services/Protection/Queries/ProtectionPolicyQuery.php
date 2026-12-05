<?php

namespace App\Services\Protection\Queries;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceProtectionState;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Services\Protection\ProtectionTime;
use App\Services\Protection\WorkstationProtectionRuleValidator;
use Illuminate\Support\Facades\DB;

/**
 * Protection policies = policies whose versions carry a `workstation_protection` rule (the
 * Protection Policies page). Creating, versioning and assigning them uses the existing policy system.
 */
class ProtectionPolicyQuery
{
    /**
     * @return list<array<string,mixed>>
     */
    public function policies(?string $search = null): array
    {
        $rules = PolicyRule::query()->where('rule_type', WorkstationProtectionRuleValidator::RULE_TYPE)->get();
        if ($rules->isEmpty()) {
            return [];
        }

        $versions = PolicyVersion::query()->whereIn('id', $rules->pluck('policy_version_id')->unique()->all())->get()->keyBy('id');
        $policies = Policy::query()
            ->whereIn('id', $versions->pluck('policy_id')->unique()->all())
            ->when($search !== null && trim($search) !== '', function ($q) use ($search): void {
                $like = Like::contains((string) $search);
                $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like]);
            })
            ->orderBy('name')
            ->get()
            ->keyBy('id');

        $assignments = DB::table('policy_assignments')->whereIn('policy_version_id', $versions->keys()->all())->get()->groupBy('policy_version_id');
        $groupNames = DeviceGroup::query()->whereIn('id', $assignments->flatten(1)->where('target_type', 'group')->pluck('target_id')->unique()->all())->pluck('name', 'id');
        $deviceNames = Device::query()->whereIn('id', $assignments->flatten(1)->where('target_type', 'device')->pluck('target_id')->unique()->all())->pluck('hostname', 'id');

        $applied = DeviceProtectionState::query()->whereNotNull('desired_config')->get(['device_id', 'desired_config'])
            ->filter(fn ($s) => ($s->desired_config['status'] ?? null) === 'success')
            ->groupBy(fn ($s) => (string) ($s->desired_config['policy_version_id'] ?? ''))
            ->map->count();

        $result = [];
        foreach ($policies as $policy) {
            $policyVersions = [];
            foreach ($versions->where('policy_id', $policy->id)->sortByDesc('version_number') as $version) {
                $rule = $rules->firstWhere('policy_version_id', $version->id);
                $config = is_array($rule?->rule_config) ? $rule->rule_config : [];
                $versionAssignments = ($assignments->get($version->id) ?? collect())->map(fn ($a) => [
                    'id' => $a->id,
                    'target_type' => $a->target_type,
                    'target_id' => $a->target_id,
                    'target_name' => $a->target_type === 'group' ? ($groupNames[$a->target_id] ?? null) : ($deviceNames[$a->target_id] ?? null),
                ])->values()->all();

                $policyVersions[] = [
                    'id' => $version->id,
                    'version_number' => (int) $version->version_number,
                    'status' => $version->status,
                    'published_at' => ProtectionTime::iso($version->published_at),
                    'enforce' => (bool) $rule?->enforce,
                    'config' => $config,
                    'summary' => $this->summary($config),
                    'assignments' => $versionAssignments,
                    'assigned_device_count' => $this->deviceCount($versionAssignments),
                    'applied_device_count' => (int) ($applied[$version->id] ?? 0),
                ];
            }

            $result[] = [
                'id' => $policy->id,
                'name' => $policy->name,
                'slug' => $policy->slug,
                'category' => $policy->category,
                'status' => $policy->status,
                'versions' => $policyVersions,
            ];
        }

        return $result;
    }

    /**
     * Human-oriented digest of a rule config for list views.
     *
     * @param  array<string,mixed>  $config
     * @return array<string,mixed>
     */
    public function summary(array $config): array
    {
        return [
            'provider' => $config['provider'] ?? 'auto',
            'protected_volumes' => collect($config['volumes'] ?? [])->where('protect', true)->pluck('volume')->values()->all(),
            'overlay_type' => $config['overlay']['type'] ?? null,
            'overlay_max_mb' => $config['overlay']['max_size_mb'] ?? null,
            'file_exclusions' => count((array) ($config['file_exclusions'] ?? [])),
            'registry_exclusions' => count((array) ($config['registry_exclusions'] ?? [])),
            'exclusion_presets' => $config['exclusion_presets'] ?? [],
            'persistent_spaces' => count((array) ($config['persistent_spaces'] ?? [])),
            'initial_mode' => $config['initial_mode'] ?? null,
            'disable_fast_startup' => $config['disable_fast_startup'] ?? null,
        ];
    }

    /**
     * Distinct devices reached by a set of assignments (device targets plus group members).
     *
     * @param  list<array<string,mixed>>  $assignments
     */
    private function deviceCount(array $assignments): int
    {
        $ids = [];
        $groupIds = [];
        foreach ($assignments as $assignment) {
            if ($assignment['target_type'] === 'device') {
                $ids[$assignment['target_id']] = true;
            } else {
                $groupIds[] = $assignment['target_id'];
            }
        }
        if ($groupIds !== []) {
            foreach (DB::table('device_group_memberships')->whereIn('device_group_id', $groupIds)->pluck('device_id') as $deviceId) {
                $ids[$deviceId] = true;
            }
        }

        return count($ids);
    }
}
