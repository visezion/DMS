<?php

namespace App\Services\Groups;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Dynamic device groups: the members follow a rule instead of being added by hand, so a DMS policy assigned to the group reaches
 * every PC of an OU (or of a naming scheme) by itself. Rule (device_groups.dynamic_rule):
 *   {match: all|any, conditions: [{attribute, op, value}]}
 *   attribute: ou (directory OU path of the computer linked to the device, for example /Campus/Lab 1, from the directory sync),
 *              hostname, os (os_name), os_version, agent_version
 *   op: equals, not_equals, starts_with, contains, in (comma list), within (ou only: that OU and every OU below it)
 * Joining and leaving go through DeviceGroupMembership (policies, removal profiles, packages). A sync that would remove more than
 * half of a group's members (when it has more than 10) stops unless forced: a broken directory sync must not strip policies.
 */
class DynamicDeviceGroups
{
    public const ATTRIBUTES = ['ou', 'hostname', 'os', 'os_version', 'agent_version'];
    public const OPS = ['equals', 'not_equals', 'starts_with', 'contains', 'in', 'within'];

    public function __construct(private readonly DeviceGroupMembership $membership, private readonly AuditLogger $audit)
    {
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array{match:string,conditions:list<array{attribute:string,op:string,value:string}>}
     */
    public function validate(array $input): array
    {
        $conditions = [];
        foreach ((array) ($input['conditions'] ?? []) as $c) {
            $attr = trim((string) ($c['attribute'] ?? ''));
            $op = (string) ($c['op'] ?? 'equals');
            $value = trim((string) ($c['value'] ?? ''));
            if ($attr === '' && $value === '') {
                continue;
            }
            if (! in_array($attr, self::ATTRIBUTES, true)) {
                throw new RuntimeException('Rules can use: '.implode(', ', self::ATTRIBUTES).'.');
            }
            if (! in_array($op, self::OPS, true) || ($op === 'within' && $attr !== 'ou')) {
                throw new RuntimeException('Unknown comparison "'.$op.'" for '.$attr.' ("within" is for ou).');
            }
            if ($value === '' || mb_strlen($value) > 500) {
                throw new RuntimeException('Every condition needs a value (at most 500 characters).');
            }
            $conditions[] = ['attribute' => $attr, 'op' => $op, 'value' => $value];
        }
        if ($conditions === []) {
            throw new RuntimeException('A dynamic group needs at least one condition, for example OU of the computer is in or below /Campus/Lab 1.');
        }

        return ['match' => (($input['match'] ?? 'all') === 'any') ? 'any' : 'all', 'conditions' => array_slice($conditions, 0, 20)];
    }

    public static function isDynamic(DeviceGroup $group): bool
    {
        return is_array($group->dynamic_rule) && ($group->dynamic_rule['conditions'] ?? []) !== [];
    }

    /** @return list<string> ids of the devices the rule selects */
    public function matchingDeviceIds(DeviceGroup $group): array
    {
        $rule = (array) $group->dynamic_rule;
        $ouByDevice = DB::table('directory_computers as c')->join('directory_ous as o', 'o.id', '=', 'c.ou_id')
            ->whereNotNull('c.device_id')->where('c.state', '!=', 'deleted')->pluck('o.path', 'c.device_id')->all();
        $ids = [];
        Device::query()->orderBy('id')->chunk(500, function ($devices) use ($rule, $ouByDevice, &$ids) {
            foreach ($devices as $d) {
                $values = [
                    'ou' => (string) ($ouByDevice[$d->id] ?? ''), 'hostname' => (string) $d->hostname, 'os' => (string) $d->os_name,
                    'os_version' => (string) $d->os_version, 'agent_version' => (string) $d->agent_version,
                ];
                if ($this->matches($values, $rule)) {
                    $ids[] = (string) $d->id;
                }
            }
        });

        return $ids;
    }

    /**
     * Makes the members of one dynamic group equal to its rule.
     *
     * @return array{added:int,removed:int,aborted:?string}
     */
    public function sync(DeviceGroup $group, bool $force = false, ?int $actor = null): array
    {
        if (! self::isDynamic($group)) {
            return ['added' => 0, 'removed' => 0, 'aborted' => null];
        }
        $want = array_flip($this->matchingDeviceIds($group));
        $have = array_flip(DB::table('device_group_memberships')->where('device_group_id', $group->id)->pluck('device_id')->map(fn ($id) => (string) $id)->all());
        $toAdd = array_keys(array_diff_key($want, $have));
        $toRemove = array_keys(array_diff_key($have, $want));
        if (! $force && count($have) > 10 && count($toRemove) > count($have) / 2) {
            $message = 'The rule would take '.count($toRemove).' of '.count($have).' devices out of the group at once. Nothing was changed. Check the directory sync; if it is expected, sync the group with "force".';
            $this->audit->log('group.dynamic.sync_stopped', 'device_group', $group->id, null, ['remove' => count($toRemove), 'members' => count($have)], $actor);

            return ['added' => 0, 'removed' => 0, 'aborted' => $message];
        }
        foreach ($toAdd as $id) {
            $this->membership->join($group->id, (string) $id, $actor);
        }
        foreach ($toRemove as $id) {
            $this->membership->leave($group->id, (string) $id, $actor);
        }
        if ($toAdd !== [] || $toRemove !== []) {
            $this->audit->log('group.dynamic.synced', 'device_group', $group->id, null, ['added' => count($toAdd), 'removed' => count($toRemove)], $actor);
        }

        return ['added' => count($toAdd), 'removed' => count($toRemove), 'aborted' => null];
    }

    /** @return array{groups:int,added:int,removed:int,stopped:int} */
    public function syncAll(?int $actor = null): array
    {
        $out = ['groups' => 0, 'added' => 0, 'removed' => 0, 'stopped' => 0];
        foreach (DeviceGroup::query()->whereNotNull('dynamic_rule')->get() as $group) {
            if (! self::isDynamic($group)) {
                continue;
            }
            $r = $this->sync($group, false, $actor);
            $out['groups']++;
            $out['added'] += $r['added'];
            $out['removed'] += $r['removed'];
            $out['stopped'] += $r['aborted'] !== null ? 1 : 0;
        }

        return $out;
    }

    /**
     * @param  array<string,string>  $values
     * @param  array<string,mixed>  $rule
     */
    public function matches(array $values, array $rule): bool
    {
        $results = [];
        foreach ((array) ($rule['conditions'] ?? []) as $c) {
            $actual = mb_strtolower($values[$c['attribute']] ?? '');
            $expected = mb_strtolower(trim((string) $c['value']));
            $results[] = match ($c['op']) {
                'equals' => $actual === $expected,
                'not_equals' => $actual !== $expected,
                'starts_with' => $expected !== '' && str_starts_with($actual, $expected),
                'contains' => $expected !== '' && str_contains($actual, $expected),
                'in' => in_array($actual, array_map(fn ($v) => mb_strtolower(trim($v)), explode(',', $expected)), true),
                'within' => $expected !== '' && ($actual === rtrim($expected, '/') || str_starts_with($actual, rtrim($expected, '/').'/')),
                default => false,
            };
        }
        if ($results === []) {
            return false;
        }

        return ($rule['match'] ?? 'all') === 'any' ? in_array(true, $results, true) : ! in_array(false, $results, true);
    }
}
