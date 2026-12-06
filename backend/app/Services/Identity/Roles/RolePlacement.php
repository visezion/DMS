<?php

namespace App\Services\Identity\Roles;

use App\Models\ConnectorInstance;
use App\Models\Identity\DirectoryAdAccount;
use App\Models\Identity\DirectoryAdGroup;
use App\Models\Identity\DirectoryAdGroupMember;
use App\Models\Identity\DirectoryUser;
use App\Services\AuditLogger;
use App\Services\Identity\Lifecycle\AdAccount;
use App\Services\Identity\Lifecycle\AdAccountDirectory;
use App\Services\Identity\Lifecycle\AdGroup;
use Throwable;

/**
 * Applies the role rules to the enabled Samba AD accounts of the managed OU, as part of the account lifecycle run:
 *
 *  - OU: an account sitting in the managed OU itself, in an OU a rule targets, or where DMS last put it, is moved to the OU the
 *    rules give (or back to the managed OU when no rule gives one). An account someone moved to another OU is left alone and
 *    reported.
 *  - Groups: DMS creates the groups the rules name in OU=DMS Groups and adds people to them. It removes only memberships it
 *    added itself (directory_ad_group_members); members someone else added are never removed.
 *
 * Disabled accounts, accounts in the quarantine OU, and people who are not active are skipped (the lifecycle handles them).
 */
class RolePlacement
{
    public function __construct(
        private readonly RoleRuleService $rules,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param  list<AdAccount>  $accounts
     * @param  array<string,true>  $skipGuids  accounts the lifecycle changes in this run (lower-case GUIDs)
     * @return array{ops:list<array<string,mixed>>,groups:array<string,array{name:string,dn:string,privileged:bool}>,rules:int}
     */
    public function plan(ConnectorInstance $samba, AdAccountDirectory $directory, array $accounts, string $managed, string $groupsOu, string $quarantine, array $skipGuids, array &$report): array
    {
        $rules = $this->rules->effectiveRules();
        $tracked = DirectoryAdGroupMember::query()->whereIn('ad_group_id', DirectoryAdGroup::query()->where('connector_instance_id', $samba->id)->pluck('id'))->get();
        $placedLinks = DirectoryAdAccount::query()->where('connector_instance_id', $samba->id)->whereNotNull('placed_ou_dn')->exists();
        if ($rules->isEmpty() && $tracked->isEmpty() && ! $placedLinks) {
            return ['ops' => [], 'groups' => [], 'rules' => 0];
        }
        $groupIndex = $this->rules->groupIndex($rules);

        // Groups the rules name, and the DMS groups that exist in AD.
        $wanted = [];
        foreach ($rules as $rule) {
            foreach ($rule->ad_groups ?? [] as $name) {
                $key = mb_strtolower($name);
                $wanted[$key] ??= ['name' => $name, 'dn' => 'CN='.RoleRuleService::escapeRdn($name).','.$groupsOu, 'privileged' => false];
                $wanted[$key]['privileged'] = $wanted[$key]['privileged'] || $rule->privileged;
            }
        }
        $adGroups = [];
        foreach ($directory->groups($groupsOu) as $g) {
            $adGroups[strtolower($g->dn)] = $g;
        }
        $known = DirectoryAdGroup::query()->where('connector_instance_id', $samba->id)->get();
        $knownById = $known->keyBy('id');
        $ops = [];
        foreach ($wanted as $g) {
            if (! isset($adGroups[strtolower($g['dn'])])) {
                $ops[] = ['op' => 'group_create', 'sam' => $g['name'], 'group' => $g['name'], 'group_dn' => $g['dn'], 'privileged' => $g['privileged']];
            }
        }

        $ruleOus = [];
        foreach ($rules as $rule) {
            if ($rule->target_ou) {
                $ruleOus[strtolower(RoleRuleService::ouDn($rule->target_ou, $managed))] = true;
            }
        }
        $links = DirectoryAdAccount::query()->where('connector_instance_id', $samba->id)->whereNotNull('directory_user_id')->get()->keyBy(fn ($l) => strtolower($l->object_guid));
        $users = DirectoryUser::query()->whereIn('id', $links->pluck('directory_user_id')->unique()->values())->get()->keyBy('id');
        $trackedByGuid = $tracked->groupBy(fn ($m) => strtolower($m->object_guid));

        foreach ($accounts as $a) {
            $guid = strtolower($a->guid);
            if ($a->disabled() || isset($skipGuids[$guid]) || ($quarantine !== '' && AdAccount::within($a->dn, $quarantine)) || AdAccount::within($a->dn, $groupsOu)) {
                continue;
            }
            $link = $links->get($guid);
            $user = $link ? $users->get($link->directory_user_id) : null;
            if ($user === null || $user->state !== 'active') {
                continue;
            }
            $want = $this->rules->resolve($user, $rules, $groupIndex);

            $parent = $a->parentDn();
            $target = $want['ou'] !== null ? RoleRuleService::ouDn($want['ou'], $managed) : null;
            $controlled = strcasecmp($parent, $managed) === 0 || ($link->placed_ou_dn && strcasecmp($parent, (string) $link->placed_ou_dn) === 0) || isset($ruleOus[strtolower($parent)]);
            if ($controlled) {
                $dest = $target ?? $managed;
                if (strcasecmp($parent, $dest) !== 0) {
                    $ops[] = ['op' => 'place', 'sam' => $a->sam, 'guid' => $guid, 'dn' => $a->dn, 'link' => $link, 'to' => $dest, 'path' => $want['ou'], 'rule' => $want['ou_rule']];
                }
            } elseif ($target !== null && strcasecmp($parent, $target) !== 0) {
                $report['accounts']['placed_elsewhere']++;
                $this->line($report, 'placed_elsewhere', $a->sam, $want['ou']);
            }

            $wantGroups = [];
            foreach ($want['groups'] as $name => $ruleName) {
                $key = mb_strtolower($name);
                $wantGroups[$key] = true;
                $g = $adGroups[strtolower($wanted[$key]['dn'])] ?? null;
                if ($g !== null && $g->has($a->dn)) {
                    continue;
                }
                $ops[] = ['op' => 'group_add', 'sam' => $a->sam, 'guid' => $guid, 'dn' => $a->dn, 'link' => $link, 'group' => $wanted[$key]['name'], 'group_dn' => $wanted[$key]['dn'], 'rule' => $ruleName, 'privileged' => $wanted[$key]['privileged']];
            }
            foreach ($trackedByGuid->get($guid, collect()) as $m) {
                $group = $knownById->get($m->ad_group_id);
                if ($group === null || isset($wantGroups[mb_strtolower($group->name)])) {
                    continue;
                }
                $g = $adGroups[strtolower($group->dn)] ?? null;
                $ops[] = ['op' => 'group_remove', 'sam' => $a->sam, 'guid' => $guid, 'dn' => $a->dn, 'link' => $link, 'group' => $group->name, 'group_dn' => $group->dn, 'member' => $m, 'still_member' => $g !== null && $g->has($a->dn), 'privileged' => $group->privileged];
            }
        }

        return ['ops' => $ops, 'groups' => $wanted, 'rules' => $rules->count()];
    }

    /**
     * Makes the changes. Every change is audited; a failure is recorded and the run goes on.
     *
     * @param  array{ops:list<array<string,mixed>>,groups:array<string,array{name:string,dn:string,privileged:bool}>,rules:int}  $placement
     * @param  callable(string,string,?string,?string):void  $line  report line: kind, sam, detail, error
     * @param  callable(string):string  $scrub
     */
    public function apply(array $placement, ConnectorInstance $samba, AdAccountDirectory $directory, string $managed, array &$report, callable $line, callable $scrub, ?int $actor): void
    {
        $now = now();
        $groupRows = [];
        foreach ($placement['groups'] as $g) {
            $row = DirectoryAdGroup::query()->firstOrNew(['connector_instance_id' => $samba->id, 'name' => $g['name']]);
            $row->forceFill(['dn' => $g['dn'], 'privileged' => $g['privileged'], 'last_seen_at' => $now])->save();
            $groupRows[mb_strtolower($g['name'])] = $row;
        }
        $ousReady = [];
        $dnByGuid = [];
        $order = ['group_create' => 0, 'place' => 1, 'group_remove' => 2, 'group_add' => 3];
        $ops = $placement['ops'];
        usort($ops, fn ($x, $y) => $order[$x['op']] <=> $order[$y['op']]);
        $failedGroups = [];

        foreach ($ops as $op) {
            try {
                switch ($op['op']) {
                    case 'group_create':
                        $directory->ensureGroup($op['group_dn'], $op['group'], 'DMS role group. Members are kept by DMS role rules; add rights to it through Group Policy.');
                        $groupRows[mb_strtolower($op['group'])]->forceFill(['dn' => $op['group_dn']])->save();
                        $report['done']['groups_created']++;
                        $this->audit->log('identity.ad_group.created', 'directory_ad_group', $groupRows[mb_strtolower($op['group'])]->id, null, ['name' => $op['group'], 'dn' => $op['group_dn'], 'privileged' => $op['privileged']], $actor);
                        break;
                    case 'place':
                        $this->ensureOuPath($directory, (string) ($op['path'] ?? ''), $managed, $ousReady);
                        $newDn = $directory->move($op['dn'], $op['to']);
                        $dnByGuid[$op['guid']] = $newDn;
                        $op['link']->forceFill(['dn' => $newDn, 'placed_ou_dn' => strcasecmp($op['to'], $managed) === 0 ? null : $op['to'], 'last_changed_at' => $now, 'last_error' => null])->save();
                        $report['done']['placed']++;
                        $this->audit->log('identity.ad_account.placed', 'directory_ad_account', $op['link']->id, ['dn' => $op['dn']], ['dn' => $newDn, 'rule' => $op['rule'], 'sam_account_name' => $op['sam']], $actor);
                        break;
                    case 'group_remove':
                        if ($op['still_member']) {
                            $directory->removeMember($op['group_dn'], $dnByGuid[$op['guid']] ?? $op['dn']);
                        }
                        $op['member']->delete();
                        $report['done']['group_removed']++;
                        $this->audit->log('identity.ad_group.member_removed', 'directory_ad_group', (string) $op['member']->ad_group_id, null, ['group' => $op['group'], 'sam_account_name' => $op['sam'], 'privileged' => $op['privileged']], $actor);
                        break;
                    case 'group_add':
                        if (isset($failedGroups[mb_strtolower($op['group'])])) {
                            throw new \RuntimeException('The group could not be created.');
                        }
                        $directory->addMember($op['group_dn'], $dnByGuid[$op['guid']] ?? $op['dn']);
                        $group = $groupRows[mb_strtolower($op['group'])];
                        DirectoryAdGroupMember::query()->firstOrCreate(['ad_group_id' => $group->id, 'object_guid' => $op['guid']], ['sam_account_name' => $op['sam'], 'rule_name' => $op['rule'], 'added_at' => $now]);
                        $report['done']['group_added']++;
                        $this->audit->log('identity.ad_group.member_added', 'directory_ad_group', $group->id, null, ['group' => $op['group'], 'sam_account_name' => $op['sam'], 'rule' => $op['rule'], 'privileged' => $op['privileged']], $actor);
                        break;
                }
            } catch (Throwable $e) {
                if ($op['op'] === 'group_create') {
                    $failedGroups[mb_strtolower($op['group'])] = true;
                }
                $message = $scrub($e->getMessage());
                if (isset($op['link'])) {
                    $op['link']->forceFill(['last_error' => $message])->save();
                }
                $report['done']['failed']++;
                $line('failed', $op['sam'], $op['op'], $message);
            }
        }
    }

    /** Creates the OUs of a rule's target path from the managed OU down, once per run. */
    private function ensureOuPath(AdAccountDirectory $directory, string $path, string $managed, array &$ready): void
    {
        $dn = $managed;
        foreach ($path === '' ? [] : explode('/', $path) as $segment) {
            $dn = 'OU='.RoleRuleService::escapeRdn($segment).','.$dn;
            if (! isset($ready[strtolower($dn)])) {
                $directory->ensureOu($dn, 'People placed here by a DMS role rule');
                $ready[strtolower($dn)] = true;
            }
        }
    }

    /** @param array<string,mixed> $report */
    private function line(array &$report, string $kind, string $sam, ?string $detail): void
    {
        $report['planned'][$kind] = ($report['planned'][$kind] ?? 0) + 1;
        if (count($report['changes']) < 200) {
            $report['changes'][] = array_filter(['kind' => $kind, 'sam' => $sam, 'detail' => $detail], fn ($v) => $v !== null);
        } else {
            $report['changes_truncated'] = true;
        }
    }
}
