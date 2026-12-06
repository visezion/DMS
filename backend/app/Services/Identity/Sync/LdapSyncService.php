<?php

namespace App\Services\Identity\Sync;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Contracts\DirectorySource;
use App\Models\ConnectorInstance;
use App\Models\ControlPlaneSetting;
use App\Models\Identity\DirectoryComputer;
use App\Models\Identity\DirectoryGroup;
use App\Models\Identity\DirectoryGroupMember;
use App\Models\Identity\DirectoryOu;
use App\Models\Identity\DirectoryUser;
use App\Services\AuditLogger;
use App\Services\Identity\DirectoryException;
use App\Services\Identity\DirectoryService;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes a DirectorySnapshot into the DMS directory model with source tracking (source = ldap:<instance id>).
 *
 * - Objects of a source are matched by external id; a name clash with a local or other-source object is reported as a
 *   conflict and never overwritten.
 * - Objects missing from the snapshot are counted per sync; after N consecutive misses they are disabled (or marked
 *   deleted for people/computers when the instance says so); a group is removed. Seen again: back to normal.
 * - Safety brake: an empty read, or one that would deprovision more than half of the existing objects, aborts the whole run
 *   unless forced (a broken filter or a half-down directory must not wipe the directory model).
 * - Dry run executes the same logic inside a transaction that is rolled back, so the preview is exact.
 */
class LdapSyncService
{
    private const MAX_CHANGE_LINES = 200;

    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly ConnectorManager $manager,
        private readonly DirectoryService $directory,
        private readonly AuditLogger $audit,
    ) {
    }

    public static function sourceFor(ConnectorInstance|string $instance): string
    {
        return 'ldap:'.($instance instanceof ConnectorInstance ? $instance->id : $instance);
    }

    /**
     * @return array<string,mixed>
     */
    public function run(ConnectorInstance $instance, bool $dryRun = false, bool $force = false, ?int $actor = null): array
    {
        $report = $this->emptyReport($instance, $dryRun);
        try {
            $connector = $this->registry->make($instance->connector);
            if (! $connector instanceof DirectorySource) {
                throw new DirectoryException('This integration is not a directory source.');
            }
            if (! $this->manager->isConfigured($instance)) {
                throw new DirectoryException('Finish configuring this directory source first.');
            }
            $snapshot = $connector->snapshot($this->manager->context($instance));
        } catch (Throwable $e) {
            $report['aborted'] = $this->manager->scrub($instance, $e->getMessage());
            $this->finish($instance, $report, $dryRun, $actor);

            return $report;
        }

        DB::beginTransaction();
        try {
            $this->apply($instance, $snapshot, $report, $force);
            if ($report['aborted'] !== null || $dryRun) {
                DB::rollBack();
            } else {
                DB::commit();
            }
        } catch (Throwable $e) {
            DB::rollBack();
            $report['aborted'] = $this->manager->scrub($instance, $e->getMessage());
        }
        $this->finish($instance, $report, $dryRun, $actor);

        return $report;
    }

    public function lastReport(ConnectorInstance|string $instance, bool $dryRun = false): ?array
    {
        $id = $instance instanceof ConnectorInstance ? $instance->id : $instance;
        $row = ControlPlaneSetting::query()->find($this->reportKey($id, $dryRun));
        $value = is_array($row?->value) ? ($row->value['value'] ?? null) : null;

        return is_array($value) ? $value : null;
    }

    /** True when a scheduled sync is due for the instance. */
    public function due(ConnectorInstance $instance): bool
    {
        if (! $instance->enabled || $instance->circuitOpen()) {
            return false;
        }
        $last = $this->lastReport($instance);
        if ($last === null || empty($last['finished_at'])) {
            return true;
        }
        $every = max(5, (int) (($instance->config ?? [])['sync_every_minutes'] ?? 60));

        return now()->diffInMinutes(\Illuminate\Support\Carbon::parse($last['finished_at']), true) >= $every;
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $report
     */
    private function apply(ConnectorInstance $instance, DirectorySnapshot $snap, array &$report, bool $force): void
    {
        $source = self::sourceFor($instance);
        $cfg = (array) ($instance->config ?? []);
        $threshold = max(1, (int) ($cfg['missing_syncs'] ?? 3));
        $deleteMissing = (bool) ($cfg['delete_missing'] ?? false);
        $now = now();

        $existingUsers = DirectoryUser::query()->where('source', $source)->get();
        if ($snap->users === [] && $existingUsers->where('state', '!=', 'deleted')->count() > 0 && ! $force) {
            $report['aborted'] = 'The directory returned no people at all, but DMS already knows people from it. Nothing was changed. Check the search base and filters (or run again with "force" if the directory really is empty).';

            return;
        }

        $dnMap = []; // lower-case DN => [type, id]
        $nameMap = []; // lower-case user name => user id (memberUid)
        $gidMap = []; // gidNumber => user ids (posixGroup primary group)

        // ----- people
        $byExternal = $existingUsers->keyBy('external_id');
        $seen = [];
        foreach ($snap->users as $row) {
            $ext = (string) $row['external_id'];
            $seen[$ext] = true;
            $user = $byExternal->get($ext);
            if (! $user) {
                $clash = DirectoryUser::query()->where('username', $row['username'])->where('state', '!=', 'deleted')->first();
                if ($clash && $clash->source !== $source) {
                    $this->count($report, 'users', 'conflict', 'Person "'.$row['username'].'" already exists from another source and was not touched.');
                    continue;
                }
                $user = $clash; // same source, new external id (for example the DN fallback changed)
            }
            $ouId = $row['ou'] !== '' ? $this->directory->ensureOuPath($row['ou'], $source)?->id : null;
            $fields = [
                'username' => $row['username'], 'display_name' => $row['display_name'], 'email' => $row['email'],
                'employee_id' => $row['employee_id'], 'department' => $row['department'], 'title' => $row['title'],
                'location' => $row['location'], 'ou_id' => $ouId, 'external_id' => $ext,
            ];
            $attributes = self::attributesOf($row);
            $state = $row['enabled'] ? 'active' : 'disabled';
            if (! $user) {
                $user = DirectoryUser::query()->create($fields + [
                    'source' => $source, 'state' => $state, 'state_changed_at' => $now, 'last_synced_at' => $now, 'missing_syncs' => 0,
                    'disabled_at' => $state === 'disabled' ? $now : null, 'custom_attributes' => $attributes ?: null,
                ]);
                $this->count($report, 'users', 'create', 'Add person '.$row['username']);
            } else {
                $dirty = ($user->custom_attributes ?? []) != $attributes;
                foreach ($fields as $k => $v) {
                    if ((string) ($user->{$k} ?? '') !== (string) ($v ?? '')) {
                        $dirty = true;
                    }
                }
                $user->forceFill($fields + ['missing_syncs' => 0, 'last_synced_at' => $now, 'custom_attributes' => $attributes ?: null])->save();
                if ($user->state !== $state) {
                    $this->directory->setUserState($user, $state, null, true);
                    $why = match ($row['disabled_reason'] ?? null) {
                        'locked' => ' (locked by an administrator in the directory)',
                        'expired' => ' (account expired)',
                        default => '',
                    };
                    $this->count($report, 'users', $state === 'disabled' ? 'disable' : 'enable', ($state === 'disabled' ? 'Disable ' : 'Re-enable ').'person '.$row['username'].($state === 'disabled' ? $why : ''));
                } elseif ($dirty) {
                    $this->count($report, 'users', 'update', 'Update person '.$row['username']);
                } else {
                    $report['users']['unchanged']++;
                }
            }
            $dnMap[strtolower($row['dn'])] = ['user', $user->id];
            $nameMap[strtolower($row['username'])] = $user->id;
            if (($row['gid'] ?? null) !== null && $row['gid'] !== '') {
                $gidMap[(string) $row['gid']][] = $user->id;
            }
        }
        $this->deprovision($existingUsers, $seen, $threshold, $deleteMissing, 'users', $report, $force, fn (DirectoryUser $u) => $u->username, true);
        if ($report['aborted'] !== null) {
            return;
        }

        // ----- computers
        if ($snap->computersIncluded) {
            $existing = DirectoryComputer::query()->where('source', $source)->get();
            $byExternal = $existing->keyBy('external_id');
            $seenC = [];
            foreach ($snap->computers as $row) {
                $ext = (string) $row['external_id'];
                $seenC[$ext] = true;
                $c = $byExternal->get($ext);
                if (! $c) {
                    $clash = DirectoryComputer::query()->where('name', $row['name'])->where('state', '!=', 'deleted')->first();
                    if ($clash && $clash->source !== $source) {
                        $this->count($report, 'computers', 'conflict', 'Computer "'.$row['name'].'" already exists from another source and was not touched.');
                        continue;
                    }
                    $c = $clash;
                }
                $ouId = $row['ou'] !== '' ? $this->directory->ensureOuPath($row['ou'], $source)?->id : null;
                $fields = ['name' => $row['name'], 'dns_name' => $row['dns_name'], 'os' => $row['os'], 'ou_id' => $ouId, 'external_id' => $ext];
                $state = $row['enabled'] ? 'active' : 'disabled';
                if (! $c) {
                    $c = DirectoryComputer::query()->create($fields + ['source' => $source, 'state' => $state, 'state_changed_at' => $now, 'last_synced_at' => $now]);
                    $this->count($report, 'computers', 'create', 'Add computer '.$row['name']);
                } else {
                    $dirty = false;
                    foreach ($fields as $k => $v) {
                        $dirty = $dirty || (string) ($c->{$k} ?? '') !== (string) ($v ?? '');
                    }
                    $c->forceFill($fields + ['missing_syncs' => 0, 'last_synced_at' => $now])->save();
                    if ($c->state !== $state) {
                        $c->forceFill(['state' => $state, 'state_changed_at' => $now])->save();
                        $this->count($report, 'computers', $state === 'disabled' ? 'disable' : 'enable', ($state === 'disabled' ? 'Disable ' : 'Re-enable ').'computer '.$row['name']);
                    } elseif ($dirty) {
                        $this->count($report, 'computers', 'update', 'Update computer '.$row['name']);
                    } else {
                        $report['computers']['unchanged']++;
                    }
                }
                $dnMap[strtolower($row['dn'])] = ['computer', $c->id];
            }
            $this->deprovision($existing, $seenC, $threshold, $deleteMissing, 'computers', $report, $force, fn (DirectoryComputer $x) => $x->name, true);
            if ($report['aborted'] !== null) {
                return;
            }
            $report['computers']['linked_devices'] = $this->directory->autoLinkDevices();
        }

        // ----- groups and membership
        if ($snap->groupsIncluded) {
            $existing = DirectoryGroup::query()->where('source', $source)->get();
            $byExternal = $existing->keyBy('external_id');
            $seenG = [];
            $groupIds = [];
            foreach ($snap->groups as $row) {
                $ext = (string) $row['external_id'];
                $seenG[$ext] = true;
                $g = $byExternal->get($ext);
                if (! $g) {
                    $clash = DirectoryGroup::query()->where('name', $row['name'])->first();
                    if ($clash && $clash->source !== $source) {
                        $this->count($report, 'groups', 'conflict', 'Group "'.$row['name'].'" already exists from another source and was not touched.');
                        continue;
                    }
                    $g = $clash;
                }
                $ouId = $row['ou'] !== '' ? $this->directory->ensureOuPath($row['ou'], $source)?->id : null;
                $fields = ['name' => $row['name'], 'description' => $row['description'], 'ou_id' => $ouId, 'external_id' => $ext];
                if (! $g) {
                    $g = DirectoryGroup::query()->create($fields + ['source' => $source, 'kind' => 'static', 'last_synced_at' => $now]);
                    $this->count($report, 'groups', 'create', 'Add group '.$row['name']);
                } else {
                    $dirty = false;
                    foreach ($fields as $k => $v) {
                        $dirty = $dirty || (string) ($g->{$k} ?? '') !== (string) ($v ?? '');
                    }
                    $g->forceFill($fields + ['missing_syncs' => 0, 'last_synced_at' => $now])->save();
                    $dirty ? $this->count($report, 'groups', 'update', 'Update group '.$row['name']) : $report['groups']['unchanged']++;
                }
                $dnMap[strtolower($row['dn'])] = ['group', $g->id];
                $groupIds[$g->id] = $row;
            }
            foreach ($groupIds as $gid => $row) {
                $want = [];
                foreach ($row['members'] as $memberDn) {
                    $hit = $dnMap[strtolower((string) $memberDn)] ?? null;
                    if ($hit === null || ($hit[0] === 'group' && $hit[1] === $gid)) {
                        $report['memberships']['unresolved']++;
                        continue;
                    }
                    $want[$hit[0].'|'.$hit[1]] = $hit;
                }
                foreach ($row['member_names'] ?? [] as $name) {
                    $id = $nameMap[strtolower((string) $name)] ?? null;
                    if ($id === null) {
                        $report['memberships']['unresolved']++;
                        continue;
                    }
                    $want['user|'.$id] = ['user', $id];
                }
                if (($row['gid'] ?? null) !== null && $row['gid'] !== '') {
                    foreach ($gidMap[(string) $row['gid']] ?? [] as $id) {
                        $want['user|'.$id] = ['user', $id];
                    }
                }
                $have = DirectoryGroupMember::query()->where('group_id', $gid)->where('source', $source)->get();
                $haveKeys = [];
                foreach ($have as $m) {
                    $key = $m->member_type.'|'.$m->member_id;
                    $haveKeys[$key] = true;
                    if (! isset($want[$key])) {
                        $m->delete();
                        $report['memberships']['removed']++;
                    }
                }
                foreach ($want as $key => [$type, $id]) {
                    if (! isset($haveKeys[$key])) {
                        DirectoryGroupMember::query()->firstOrCreate(['group_id' => $gid, 'member_type' => $type, 'member_id' => $id], ['source' => $source]);
                        $report['memberships']['added']++;
                    }
                }
            }
            $this->deprovision($existing, $seenG, $threshold, true, 'groups', $report, $force, fn (DirectoryGroup $x) => $x->name, false);
        }

        $this->directory->refreshDynamicGroups();
    }

    /**
     * The stored attributes of a synced person: the extra directory attributes plus DMS keys (prefixed "dms.", which is not
     * a valid LDAP attribute name) for the lock and expiry status, so the page and the rules can show and use them.
     *
     * @param  array<string,mixed>  $row
     * @return array<string,string>
     */
    public static function attributesOf(array $row): array
    {
        $out = [];
        foreach ((array) ($row['attributes'] ?? []) as $name => $value) {
            $out[(string) $name] = (string) $value;
        }
        if (($row['lock'] ?? 'none') !== 'none') {
            $out['dms.lock'] = (string) $row['lock'];
        }
        if (! empty($row['expires_at'])) {
            $out['dms.expires_at'] = gmdate('Y-m-d\TH:i:s\Z', (int) $row['expires_at']);
        }
        if (! empty($row['disabled_reason'])) {
            $out['dms.disabled_reason'] = (string) $row['disabled_reason'];
        }
        ksort($out);

        return $out;
    }

    /**
     * Counts a miss for every sourced object that is not in the snapshot and deprovisions it after $threshold misses.
     *
     * @param  \Illuminate\Support\Collection<int,\Illuminate\Database\Eloquent\Model>  $existing
     * @param  array<string,mixed>  $seen
     * @param  array<string,mixed>  $report
     */
    private function deprovision($existing, array $seen, int $threshold, bool $deleteMissing, string $kind, array &$report, bool $force, \Closure $label, bool $stateful): void
    {
        $missing = $existing->filter(fn ($m) => ! isset($seen[(string) $m->external_id]) && ($m->state ?? 'active') !== 'deleted');
        $active = $existing->filter(fn ($m) => ($m->state ?? 'active') !== 'deleted')->count();
        $willAct = $missing->filter(fn ($m) => ($m->missing_syncs + 1) >= $threshold && ($m->state ?? 'active') !== 'disabled')->count();
        if (! $force && $active > 10 && $willAct > $active / 2) {
            $report['aborted'] = 'This sync would remove or disable '.$willAct.' of '.$active.' '.$kind.' at once. Nothing was changed. If that is expected, run the sync again with "force".';

            return;
        }
        foreach ($missing as $m) {
            $m->forceFill(['missing_syncs' => $m->missing_syncs + 1])->save();
            $report[$kind]['missing']++;
            if ($m->missing_syncs < $threshold) {
                continue;
            }
            if (! $stateful) {
                DirectoryGroupMember::query()->where('group_id', $m->id)->orWhere(fn ($q) => $q->where('member_type', 'group')->where('member_id', $m->id))->delete();
                $this->count($report, $kind, 'remove', 'Remove '.rtrim($kind, 's').' '.$label($m).' (missing for '.$m->missing_syncs.' syncs)');
                $m->delete();
            } elseif ($m->state !== 'disabled' || ($deleteMissing && $m->state !== 'deleted')) {
                $target = $deleteMissing ? 'deleted' : 'disabled';
                if ($m instanceof DirectoryUser) {
                    $this->directory->setUserState($m, $target, null, true);
                } else {
                    $m->forceFill(['state' => $target, 'state_changed_at' => now()])->save();
                }
                $this->count($report, $kind, 'deprovision', ucfirst($target === 'deleted' ? 'Mark deleted' : 'Disable').' '.rtrim($kind, 's').' '.$label($m).' (missing for '.$m->missing_syncs.' syncs)');
            }
        }
    }

    /**
     * @param  array<string,mixed>  $report
     */
    private function count(array &$report, string $kind, string $action, string $line): void
    {
        $report[$kind][$action] = ($report[$kind][$action] ?? 0) + 1;
        if (count($report['changes']) < self::MAX_CHANGE_LINES) {
            $report['changes'][] = $line;
        } else {
            $report['changes_truncated'] = true;
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function emptyReport(ConnectorInstance $instance, bool $dryRun): array
    {
        $base = ['create' => 0, 'update' => 0, 'unchanged' => 0, 'disable' => 0, 'enable' => 0, 'missing' => 0, 'deprovision' => 0, 'remove' => 0, 'conflict' => 0];

        return [
            'instance_id' => $instance->id, 'instance' => $instance->name, 'dry_run' => $dryRun,
            'started_at' => now()->toIso8601String(), 'finished_at' => null, 'aborted' => null,
            'users' => $base, 'groups' => $base, 'computers' => $base + ['linked_devices' => 0],
            'memberships' => ['added' => 0, 'removed' => 0, 'unresolved' => 0],
            'changes' => [], 'changes_truncated' => false,
        ];
    }

    /**
     * @param  array<string,mixed>  $report
     */
    private function finish(ConnectorInstance $instance, array &$report, bool $dryRun, ?int $actor): void
    {
        $report['finished_at'] = now()->toIso8601String();
        ControlPlaneSetting::query()->updateOrCreate(['key' => $this->reportKey($instance->id, $dryRun)], ['value' => ['value' => $report]]);
        $summary = ['dry_run' => $dryRun, 'aborted' => $report['aborted'], 'users' => $report['users'], 'groups' => $report['groups'], 'computers' => $report['computers'], 'memberships' => $report['memberships']];
        $this->audit->log($dryRun ? 'directory.sync.preview' : 'directory.sync.run', 'connector_instance', $instance->id, null, $summary, $actor);
    }

    private function reportKey(string $instanceId, bool $dryRun): string
    {
        return 'directory.sync.'.($dryRun ? 'preview' : 'last').'.'.$instanceId;
    }
}
