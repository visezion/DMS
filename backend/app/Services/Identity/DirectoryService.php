<?php

namespace App\Services\Identity;

use App\Models\Device;
use App\Models\Identity\DirectoryComputer;
use App\Models\Identity\DirectoryGroup;
use App\Models\Identity\DirectoryGroupMember;
use App\Models\Identity\DirectoryOu;
use App\Models\Identity\DirectoryUser;
use App\Services\AuditLogger;
use Illuminate\Support\Str;

/**
 * The DMS directory model: OU tree, people, groups (nested, static and dynamic), computers. DMS owns this model; the
 * LDAP connector only fills it (source = ldap:<instance>) and sourced objects are read-only here.
 */
class DirectoryService
{
    public const USER_FIELDS = ['username', 'display_name', 'email', 'employee_id', 'department', 'title', 'location'];
    public const MAX_DEPTH = 10;

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    // ---------------------------------------------------------------- OUs

    public function createOu(string $name, ?string $parentId, ?string $description = null, ?int $actor = null, string $source = 'local', ?string $externalId = null): DirectoryOu
    {
        $name = $this->cleanName($name, 'The unit name');
        $parent = $parentId ? DirectoryOu::query()->find($parentId) : null;
        if ($parentId && ! $parent) {
            throw new DirectoryException('The parent unit does not exist.');
        }
        $path = ($parent?->path ?? '').'/'.$name;
        if (substr_count($path, '/') > self::MAX_DEPTH) {
            throw new DirectoryException('Units can be nested at most '.self::MAX_DEPTH.' levels deep.');
        }
        if (DirectoryOu::query()->where('path', $path)->exists()) {
            throw new DirectoryException('A unit with this name already exists in that place.');
        }
        $ou = DirectoryOu::query()->create([
            'parent_id' => $parent?->id, 'name' => $name, 'path' => $path, 'description' => $description,
            'source' => $source, 'external_id' => $externalId,
        ]);
        $this->audit->log('directory.ou.created', 'directory_ou', $ou->id, null, ['path' => $path, 'source' => $source], $actor);

        return $ou;
    }

    public function deleteOu(DirectoryOu $ou, ?int $actor = null): void
    {
        $this->assertLocal($ou->source, 'unit');
        if (DirectoryOu::query()->where('parent_id', $ou->id)->exists()
            || DirectoryUser::query()->where('ou_id', $ou->id)->exists()
            || DirectoryGroup::query()->where('ou_id', $ou->id)->exists()
            || DirectoryComputer::query()->where('ou_id', $ou->id)->exists()) {
            throw new DirectoryException('This unit is not empty. Move or remove what is inside it first.');
        }
        $this->audit->log('directory.ou.deleted', 'directory_ou', $ou->id, ['path' => $ou->path], null, $actor);
        $ou->delete();
    }

    /** Finds or creates the OU chain for a path like "/Campus/Lab 1" (used by import and sync). */
    public function ensureOuPath(string $path, string $source = 'local', ?int $actor = null): ?DirectoryOu
    {
        $parts = array_values(array_filter(array_map('trim', explode('/', $path)), fn ($p) => $p !== ''));
        $parentId = null;
        $ou = null;
        foreach ($parts as $part) {
            $ou = DirectoryOu::query()->where('path', ($ou?->path ?? '').'/'.$part)->first()
                ?? $this->createOu($part, $parentId, null, $actor, $source);
            $parentId = $ou->id;
        }

        return $ou;
    }

    // ---------------------------------------------------------------- users

    /**
     * @param  array<string,mixed>  $data
     */
    public function createUser(array $data, ?int $actor = null, string $source = 'local', ?string $externalId = null): DirectoryUser
    {
        $clean = $this->cleanUserData($data);
        if (($clean['username'] ?? '') === '') {
            throw new DirectoryException('A user name is required.');
        }
        if (DirectoryUser::query()->where('username', $clean['username'])->where('state', '!=', 'deleted')->exists()) {
            throw new DirectoryException('The user name "'.$clean['username'].'" is already in use.');
        }
        $user = DirectoryUser::query()->create($clean + [
            'ou_id' => $this->resolveOuId($data['ou_id'] ?? null),
            'state' => 'active', 'state_changed_at' => now(), 'source' => $source, 'external_id' => $externalId,
            'custom_attributes' => is_array($data['custom_attributes'] ?? null) ? $data['custom_attributes'] : null,
        ]);
        $this->audit->log('directory.user.created', 'directory_user', $user->id, null, ['username' => $user->username, 'source' => $source], $actor);
        if ($source === 'local') {
            $this->refreshDynamicGroups();
        }

        return $user;
    }

    /**
     * @param  array<string,mixed>  $data
     */
    public function updateUser(DirectoryUser $user, array $data, ?int $actor = null): DirectoryUser
    {
        $before = $user->only(self::USER_FIELDS);
        $changes = [];
        if ($user->source === 'local') {
            $changes = $this->cleanUserData($data + $user->only(self::USER_FIELDS));
            if (($changes['username'] ?? '') === '') {
                throw new DirectoryException('A user name is required.');
            }
            if ($changes['username'] !== $user->username
                && DirectoryUser::query()->where('username', $changes['username'])->where('id', '!=', $user->id)->where('state', '!=', 'deleted')->exists()) {
                throw new DirectoryException('The user name "'.$changes['username'].'" is already in use.');
            }
            if (array_key_exists('ou_id', $data)) {
                $changes['ou_id'] = $this->resolveOuId($data['ou_id']);
            }
            if (array_key_exists('custom_attributes', $data) && is_array($data['custom_attributes'])) {
                $changes['custom_attributes'] = $data['custom_attributes'];
            }
        } elseif ($this->touchesSourcedFields($data, $user)) {
            throw new DirectoryException('This person comes from '.$this->sourceLabel($user->source).' and is read-only here. Change it in the source directory; the next sync updates DMS.');
        }
        if (array_key_exists('console_user_id', $data)) {
            $changes['console_user_id'] = $data['console_user_id'] !== null && $data['console_user_id'] !== '' ? (int) $data['console_user_id'] : null;
        }
        $user->forceFill($changes)->save();
        $this->audit->log('directory.user.updated', 'directory_user', $user->id, $before, $user->only(self::USER_FIELDS), $actor);
        $this->refreshDynamicGroups();

        return $user;
    }

    public function setUserState(DirectoryUser $user, string $state, ?int $actor = null, bool $fromSync = false): DirectoryUser
    {
        if (! in_array($state, DirectoryUser::STATES, true)) {
            throw new DirectoryException('Unknown state.');
        }
        if ($user->source !== 'local' && ! $fromSync) {
            throw new DirectoryException('This person comes from '.$this->sourceLabel($user->source).'. Disable them in the source directory; DMS follows on the next sync.');
        }
        if ($user->state === $state) {
            return $user;
        }
        $from = $user->state;
        $now = now();
        $user->forceFill([
            'state' => $state,
            'state_changed_at' => $now,
            'suspended_at' => $state === 'suspended' ? $now : ($state === 'active' ? null : $user->suspended_at),
            'disabled_at' => $state === 'disabled' ? $now : ($state === 'active' ? null : $user->disabled_at),
            'deleted_at' => $state === 'deleted' ? $now : null,
        ])->save();
        $this->audit->log('directory.user.state', 'directory_user', $user->id, ['state' => $from], ['state' => $state, 'by_sync' => $fromSync], $actor);
        if (! $fromSync) {
            $this->refreshDynamicGroups(); // a sync refreshes once at its end
        }

        return $user;
    }

    // ---------------------------------------------------------------- groups

    /**
     * @param  array<string,mixed>|null  $rule  for dynamic groups: {match: all|any, conditions: [{attribute, op, value}]}
     */
    public function createGroup(string $name, string $kind = 'static', ?array $rule = null, ?string $description = null, ?string $ouId = null, ?int $actor = null, string $source = 'local', ?string $externalId = null): DirectoryGroup
    {
        $name = $this->cleanName($name, 'The group name');
        if (! in_array($kind, ['static', 'dynamic'], true)) {
            throw new DirectoryException('A group is either static or dynamic.');
        }
        if ($kind === 'dynamic') {
            $rule = $this->validateRule($rule);
        } else {
            $rule = null;
        }
        if (DirectoryGroup::query()->where('name', $name)->exists()) {
            throw new DirectoryException('A group named "'.$name.'" already exists.');
        }
        $group = DirectoryGroup::query()->create([
            'name' => $name, 'kind' => $kind, 'rule' => $rule, 'description' => $description,
            'ou_id' => $this->resolveOuId($ouId), 'source' => $source, 'external_id' => $externalId,
        ]);
        $this->audit->log('directory.group.created', 'directory_group', $group->id, null, ['name' => $name, 'kind' => $kind, 'source' => $source], $actor);
        if ($kind === 'dynamic') {
            $this->refreshDynamicGroup($group);
        }

        return $group;
    }

    /**
     * @param  array<string,mixed>|null  $rule
     */
    public function updateGroup(DirectoryGroup $group, string $name, ?string $description, ?array $rule, ?int $actor = null): DirectoryGroup
    {
        $this->assertLocal($group->source, 'group');
        $name = $this->cleanName($name, 'The group name');
        if (DirectoryGroup::query()->where('name', $name)->where('id', '!=', $group->id)->exists()) {
            throw new DirectoryException('A group named "'.$name.'" already exists.');
        }
        $group->forceFill(['name' => $name, 'description' => $description, 'rule' => $group->kind === 'dynamic' ? $this->validateRule($rule) : null])->save();
        $this->audit->log('directory.group.updated', 'directory_group', $group->id, null, ['name' => $name], $actor);
        if ($group->kind === 'dynamic') {
            $this->refreshDynamicGroup($group);
        }

        return $group;
    }

    public function deleteGroup(DirectoryGroup $group, ?int $actor = null): void
    {
        $this->assertLocal($group->source, 'group');
        DirectoryGroupMember::query()->where('group_id', $group->id)->orWhere(fn ($q) => $q->where('member_type', 'group')->where('member_id', $group->id))->delete();
        $this->audit->log('directory.group.deleted', 'directory_group', $group->id, ['name' => $group->name], null, $actor);
        $group->delete();
    }

    public function addMember(DirectoryGroup $group, string $type, string $memberId, ?int $actor = null, string $source = 'local'): void
    {
        if ($group->kind === 'dynamic' && $source !== 'dynamic') {
            throw new DirectoryException('Members of a dynamic group follow its rule. Change the rule instead.');
        }
        if ($group->source !== 'local' && $source === 'local') {
            throw new DirectoryException('This group comes from '.$this->sourceLabel($group->source).' and its members are read-only here.');
        }
        if (! in_array($type, ['user', 'group', 'computer'], true)) {
            throw new DirectoryException('A member is a person, a computer or another group.');
        }
        $exists = match ($type) {
            'user' => DirectoryUser::query()->whereKey($memberId)->exists(),
            'computer' => DirectoryComputer::query()->whereKey($memberId)->exists(),
            'group' => DirectoryGroup::query()->whereKey($memberId)->exists(),
        };
        if (! $exists) {
            throw new DirectoryException('That member does not exist.');
        }
        if ($type === 'group') {
            if ($memberId === $group->id || $this->groupContains($memberId, $group->id)) {
                throw new DirectoryException('That would make a group contain itself.');
            }
            if ($this->nestingDepth($group->id) + $this->subtreeDepth($memberId) > self::MAX_DEPTH) {
                throw new DirectoryException('Groups can be nested at most '.self::MAX_DEPTH.' levels deep.');
            }
        }
        DirectoryGroupMember::query()->firstOrCreate(
            ['group_id' => $group->id, 'member_type' => $type, 'member_id' => $memberId],
            ['source' => $source]
        );
        if ($source === 'local') {
            $this->audit->log('directory.group.member_added', 'directory_group', $group->id, null, ['type' => $type, 'member_id' => $memberId], $actor);
        }
    }

    public function removeMember(DirectoryGroup $group, string $type, string $memberId, ?int $actor = null, bool $fromSync = false): void
    {
        if (! $fromSync) {
            if ($group->kind === 'dynamic') {
                throw new DirectoryException('Members of a dynamic group follow its rule. Change the rule instead.');
            }
            if ($group->source !== 'local') {
                throw new DirectoryException('This group comes from '.$this->sourceLabel($group->source).' and its members are read-only here.');
            }
        }
        DirectoryGroupMember::query()->where(['group_id' => $group->id, 'member_type' => $type, 'member_id' => $memberId])->delete();
        if (! $fromSync) {
            $this->audit->log('directory.group.member_removed', 'directory_group', $group->id, ['type' => $type, 'member_id' => $memberId], null, $actor);
        }
    }

    /** True when $groupId (directly or through nesting) contains $needleGroupId. */
    public function groupContains(string $groupId, string $needleGroupId, array $seen = []): bool
    {
        if (isset($seen[$groupId])) {
            return false;
        }
        $seen[$groupId] = true;
        $children = DirectoryGroupMember::query()->where('group_id', $groupId)->where('member_type', 'group')->pluck('member_id')->all();
        foreach ($children as $child) {
            if ($child === $needleGroupId || $this->groupContains($child, $needleGroupId, $seen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every person who is in the group directly or through nested groups (inactive people included; filter by state yourself).
     *
     * @return array<int,string>
     */
    public function effectiveUserIds(string $groupId): array
    {
        return $this->effectiveMembers($groupId, 'user');
    }

    /**
     * @return array<int,string>
     */
    public function effectiveMembers(string $groupId, string $type, array &$seen = []): array
    {
        if (isset($seen[$groupId])) {
            return [];
        }
        $seen[$groupId] = true;
        $rows = DirectoryGroupMember::query()->where('group_id', $groupId)->get(['member_type', 'member_id']);
        $ids = $rows->where('member_type', $type)->pluck('member_id')->all();
        foreach ($rows->where('member_type', 'group') as $child) {
            $ids = array_merge($ids, $this->effectiveMembers($child->member_id, $type, $seen));
        }

        return array_values(array_unique($ids));
    }

    /**
     * Groups a person belongs to, directly or because a group they are in sits inside another group.
     *
     * @return array<int,string> group ids
     */
    public function groupsOfMember(string $type, string $memberId): array
    {
        $direct = DirectoryGroupMember::query()->where('member_type', $type)->where('member_id', $memberId)->pluck('group_id')->all();
        $all = [];
        $queue = $direct;
        while ($queue) {
            $gid = array_shift($queue);
            if (isset($all[$gid])) {
                continue;
            }
            $all[$gid] = true;
            foreach (DirectoryGroupMember::query()->where('member_type', 'group')->where('member_id', $gid)->pluck('group_id')->all() as $parent) {
                $queue[] = $parent;
            }
        }

        return array_keys($all);
    }

    private function nestingDepth(string $groupId, array $seen = []): int
    {
        if (isset($seen[$groupId])) {
            return 0;
        }
        $seen[$groupId] = true;
        $parents = DirectoryGroupMember::query()->where('member_type', 'group')->where('member_id', $groupId)->pluck('group_id')->all();
        $max = 0;
        foreach ($parents as $p) {
            $max = max($max, 1 + $this->nestingDepth($p, $seen));
        }

        return $max;
    }

    private function subtreeDepth(string $groupId, array $seen = []): int
    {
        if (isset($seen[$groupId])) {
            return 0;
        }
        $seen[$groupId] = true;
        $max = 0;
        foreach (DirectoryGroupMember::query()->where('group_id', $groupId)->where('member_type', 'group')->pluck('member_id')->all() as $c) {
            $max = max($max, 1 + $this->subtreeDepth($c, $seen));
        }

        return $max + 1;
    }

    // ---------------------------------------------------------------- dynamic groups

    public const RULE_ATTRIBUTES = ['department', 'title', 'location', 'employee_id', 'email', 'state', 'ou', 'source'];

    /** Friendly names of the rule attributes for the group pages (the technical key stays the option value). */
    public const RULE_ATTRIBUTE_LABELS = ['department' => 'Department', 'title' => 'Title', 'location' => 'Location', 'employee_id' => 'Employee ID', 'email' => 'E-mail', 'state' => 'State', 'ou' => 'OU', 'source' => 'Source'];
    public const RULE_OPS = ['equals', 'not_equals', 'contains', 'starts_with', 'in', 'has'];

    /**
     * @param  array<string,mixed>|null  $rule
     * @return array<string,mixed>
     */
    public function validateRule(?array $rule): array
    {
        $match = (($rule['match'] ?? 'all') === 'any') ? 'any' : 'all';
        $conditions = [];
        foreach (($rule['conditions'] ?? []) as $c) {
            $attr = (string) ($c['attribute'] ?? '');
            $op = (string) ($c['op'] ?? 'equals');
            $value = trim((string) ($c['value'] ?? ''));
            if ($attr === '' && $value === '') {
                continue;
            }
            if (! in_array($attr, self::RULE_ATTRIBUTES, true) && ! str_starts_with($attr, 'attr.')) {
                throw new DirectoryRuleException('Rules can use: department, title, location, employee_id, email, state, ou, source or attr.<name> for custom attributes.');
            }
            if (! in_array($op, self::RULE_OPS, true)) {
                throw new DirectoryRuleException('Unknown rule comparison "'.$op.'".');
            }
            if ($value === '') {
                throw new DirectoryRuleException('Every rule needs a value to compare with.');
            }
            $conditions[] = ['attribute' => $attr, 'op' => $op, 'value' => $value];
        }
        if ($conditions === []) {
            throw new DirectoryRuleException('A dynamic group needs at least one rule, for example department equals Science.');
        }

        return ['match' => $match, 'conditions' => $conditions];
    }

    public function userMatchesRule(DirectoryUser $user, array $rule): bool
    {
        $results = [];
        foreach ($rule['conditions'] ?? [] as $c) {
            $attr = (string) $c['attribute'];
            $actual = match (true) {
                $attr === 'ou' => (string) (DirectoryOu::query()->whereKey($user->ou_id)->value('path') ?? ''),
                str_starts_with($attr, 'attr.') => self::customAttribute($user, substr($attr, 5)),
                default => (string) ($user->{$attr} ?? ''),
            };
            $expected = (string) $c['value'];
            $a = mb_strtolower($actual);
            $e = mb_strtolower($expected);
            $results[] = match ($c['op']) {
                'equals' => $a === $e,
                'not_equals' => $a !== $e,
                'contains' => $e !== '' && str_contains($a, $e),
                'starts_with' => $e !== '' && str_starts_with($a, $e),
                'in' => in_array($a, array_map(fn ($v) => mb_strtolower(trim($v)), explode(',', $expected)), true),
                'has' => in_array($e, array_map(fn ($v) => mb_strtolower(trim($v)), preg_split('/[,;]/', $actual) ?: []), true),
                default => false,
            };
        }
        if ($results === []) {
            return false;
        }

        return ($rule['match'] ?? 'all') === 'any' ? in_array(true, $results, true) : ! in_array(false, $results, true);
    }

    /** A stored custom attribute by name, ignoring case (directory attribute names are stored in lower case). */
    public static function customAttribute(DirectoryUser $user, string $name): string
    {
        $attrs = $user->custom_attributes ?? [];
        if (array_key_exists($name, $attrs)) {
            return (string) $attrs[$name];
        }
        foreach ($attrs as $k => $v) {
            if (strcasecmp((string) $k, $name) === 0) {
                return (string) $v;
            }
        }

        return '';
    }

    /**
     * @return array<int,string> ids of active people matching the rule
     */
    public function evaluateDynamic(DirectoryGroup $group): array
    {
        $rule = is_array($group->rule) ? $group->rule : [];
        $ids = [];
        DirectoryUser::query()->where('state', 'active')->orderBy('id')->chunk(500, function ($users) use ($rule, &$ids) {
            foreach ($users as $u) {
                if ($this->userMatchesRule($u, $rule)) {
                    $ids[] = $u->id;
                }
            }
        });

        return $ids;
    }

    /** Makes the stored membership of one dynamic group equal to its rule. @return array{added:int,removed:int} */
    public function refreshDynamicGroup(DirectoryGroup $group): array
    {
        $want = array_flip($this->evaluateDynamic($group));
        $have = DirectoryGroupMember::query()->where('group_id', $group->id)->where('member_type', 'user')->pluck('member_id')->all();
        $haveSet = array_flip($have);
        $added = 0;
        $removed = 0;
        foreach (array_diff_key($want, $haveSet) as $id => $_) {
            $this->addMember($group, 'user', (string) $id, null, 'dynamic');
            $added++;
        }
        foreach (array_diff_key($haveSet, $want) as $id => $_) {
            $this->removeMember($group, 'user', (string) $id, null, true);
            $removed++;
        }

        return ['added' => $added, 'removed' => $removed];
    }

    public function refreshDynamicGroups(): void
    {
        foreach (DirectoryGroup::query()->where('kind', 'dynamic')->get() as $g) {
            $this->refreshDynamicGroup($g);
        }
    }

    // ---------------------------------------------------------------- computers

    public function createComputer(string $name, ?string $deviceId = null, ?string $ouId = null, ?int $actor = null, string $source = 'local', ?string $externalId = null): DirectoryComputer
    {
        $name = $this->cleanName($name, 'The computer name');
        if (DirectoryComputer::query()->where('name', $name)->where('state', '!=', 'deleted')->exists()) {
            throw new DirectoryException('A computer named "'.$name.'" already exists.');
        }
        $computer = DirectoryComputer::query()->create([
            'name' => $name, 'ou_id' => $this->resolveOuId($ouId), 'state' => 'active', 'state_changed_at' => now(),
            'source' => $source, 'external_id' => $externalId,
        ]);
        if ($deviceId !== null && $deviceId !== '') {
            $this->linkDevice($computer, $deviceId, $actor);
        }
        $this->audit->log('directory.computer.created', 'directory_computer', $computer->id, null, ['name' => $name, 'source' => $source], $actor);

        return $computer;
    }

    public function linkDevice(DirectoryComputer $computer, ?string $deviceId, ?int $actor = null): DirectoryComputer
    {
        if ($deviceId === null || $deviceId === '') {
            $computer->forceFill(['device_id' => null])->save();
        } else {
            if (! Device::query()->whereKey($deviceId)->exists()) {
                throw new DirectoryException('That device is not enrolled in DMS.');
            }
            $taken = DirectoryComputer::query()->where('device_id', $deviceId)->where('id', '!=', $computer->id)->first();
            if ($taken) {
                throw new DirectoryException('That device is already linked to the computer "'.$taken->name.'".');
            }
            $computer->forceFill(['device_id' => $deviceId])->save();
        }
        $this->audit->log('directory.computer.linked', 'directory_computer', $computer->id, null, ['device_id' => $deviceId], $actor);

        return $computer;
    }

    /** Links computers to devices that have the same host name (case-insensitive, domain suffix ignored). @return int links made */
    public function autoLinkDevices(?int $actor = null): int
    {
        $linked = 0;
        foreach (DirectoryComputer::query()->whereNull('device_id')->where('state', '!=', 'deleted')->get() as $computer) {
            $short = strtolower(explode('.', $computer->name)[0]);
            $device = Device::query()->whereRaw('lower(hostname) = ?', [$short])->first();
            if ($device && ! DirectoryComputer::query()->where('device_id', $device->id)->exists()) {
                $computer->forceFill(['device_id' => $device->id])->save();
                $linked++;
            }
        }
        if ($linked > 0) {
            $this->audit->log('directory.computer.auto_linked', 'directory_computer', 'bulk', null, ['count' => $linked], $actor);
        }

        return $linked;
    }

    // ---------------------------------------------------------------- CSV import / export

    public const CSV_COLUMNS = ['username', 'display_name', 'email', 'employee_id', 'department', 'title', 'location', 'ou', 'state'];

    /**
     * Parses and (optionally) applies a CSV of people. Local people are created or updated by user name; people that come from
     * a directory source are skipped.
     *
     * @return array{created:int,updated:int,skipped:int,errors:array<int,string>,rows:array<int,array<string,mixed>>}
     */
    public function importCsv(string $csv, bool $apply, ?int $actor = null): array
    {
        if (strlen($csv) > 2_000_000) {
            throw new DirectoryException('The file is larger than 2 MB. Split it into smaller files.');
        }
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $lines = preg_split('/\r\n|\n|\r/', trim($csv)) ?: [];
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), str_getcsv((string) array_shift($lines), ',', '"', ''));
        if (! in_array('username', $header, true)) {
            throw new DirectoryException('The first row must be a header that includes a "username" column. Known columns: '.implode(', ', self::CSV_COLUMNS).'.');
        }
        if (count($lines) > 5000) {
            throw new DirectoryException('At most 5000 people can be imported at once.');
        }
        $out = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [], 'rows' => []];
        $seen = [];
        foreach ($lines as $i => $line) {
            $n = $i + 2;
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, ',', '"', '');
            $row = [];
            foreach ($header as $idx => $col) {
                if (in_array($col, self::CSV_COLUMNS, true)) {
                    $row[$col] = trim((string) ($cells[$idx] ?? ''));
                }
            }
            $username = strtolower($row['username'] ?? '');
            if ($username === '') {
                $out['errors'][] = "Row {$n}: user name is empty.";
                $out['skipped']++;
                continue;
            }
            if (isset($seen[$username])) {
                $out['errors'][] = "Row {$n}: \"{$username}\" appears more than once in the file.";
                $out['skipped']++;
                continue;
            }
            $seen[$username] = true;
            $existing = DirectoryUser::query()->where('username', $username)->where('state', '!=', 'deleted')->first();
            try {
                $payload = array_merge($row, ['username' => $username]);
                $ouPath = $row['ou'] ?? '';
                $state = strtolower($row['state'] ?? '');
                if ($state !== '' && ! in_array($state, DirectoryUser::STATES, true)) {
                    throw new DirectoryException('unknown state "'.$state.'"');
                }
                if ($existing && $existing->source !== 'local') {
                    $out['skipped']++;
                    $out['errors'][] = "Row {$n}: \"{$username}\" comes from ".$this->sourceLabel($existing->source).' and is not changed by imports.';
                    continue;
                }
                $this->cleanUserData($payload); // validates user name and email in the preview too
                $out['rows'][] = ['row' => $n, 'username' => $username, 'action' => $existing ? 'update' : 'create'];
                if ($apply) {
                    if ($ouPath !== '') {
                        $payload['ou_id'] = $this->ensureOuPath($ouPath, 'local', $actor)?->id;
                    }
                    $user = $existing ? $this->updateUser($existing, $payload, $actor) : $this->createUser($payload, $actor);
                    if ($state !== '') {
                        $this->setUserState($user, $state, $actor);
                    }
                }
                $existing ? $out['updated']++ : $out['created']++;
            } catch (DirectoryException $e) {
                $out['errors'][] = "Row {$n}: ".$e->getMessage();
                $out['skipped']++;
            }
        }
        if ($apply) {
            $this->audit->log('directory.users.imported', 'directory_user', 'bulk', null, ['created' => $out['created'], 'updated' => $out['updated'], 'skipped' => $out['skipped']], $actor);
            $this->refreshDynamicGroups();
        }

        return $out;
    }

    public function exportCsv(): string
    {
        $fh = fopen('php://temp', 'w+');
        fputcsv($fh, self::CSV_COLUMNS, ',', '"', '');
        $ous = DirectoryOu::query()->pluck('path', 'id');
        DirectoryUser::query()->where('state', '!=', 'deleted')->orderBy('username')->chunk(500, function ($users) use ($fh, $ous) {
            foreach ($users as $u) {
                $cells = [$u->username, $u->display_name, $u->email, $u->employee_id, $u->department, $u->title, $u->location, $ous[$u->ou_id] ?? '', $u->state];
                fputcsv($fh, array_map([$this, 'csvSafe'], $cells), ',', '"', '');
            }
        });
        rewind($fh);

        return (string) stream_get_contents($fh);
    }

    /** Spreadsheet formula injection: a cell that starts with = + - @ tab or CR is prefixed so it is read as text. */
    public function csvSafe(mixed $value): string
    {
        $s = (string) ($value ?? '');

        return $s !== '' && strpbrk($s[0], "=+-@\t\r") !== false ? "'".$s : $s;
    }

    // ---------------------------------------------------------------- helpers

    public function sourceLabel(string $source): string
    {
        return str_starts_with($source, 'ldap:') ? 'the directory server ('.substr($source, 5).')' : $source;
    }

    private function assertLocal(string $source, string $what): void
    {
        if ($source !== 'local') {
            throw new DirectoryException('This '.$what.' comes from '.$this->sourceLabel($source).' and is read-only here.');
        }
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function touchesSourcedFields(array $data, DirectoryUser $user): bool
    {
        foreach (self::USER_FIELDS as $f) {
            if (array_key_exists($f, $data) && trim((string) $data[$f]) !== (string) ($user->{$f} ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,string|null>
     */
    private function cleanUserData(array $data): array
    {
        $out = [];
        foreach (self::USER_FIELDS as $f) {
            $v = isset($data[$f]) ? trim((string) $data[$f]) : '';
            $out[$f] = $v === '' ? null : mb_substr($v, 0, 255);
        }
        $out['username'] = strtolower((string) ($out['username'] ?? ''));
        if ($out['username'] !== '' && ! preg_match('/^[a-z0-9][a-z0-9._@\\-]{0,189}$/', $out['username'])) {
            throw new DirectoryException('User names may contain letters, digits and . _ - @ only.');
        }
        if ($out['email'] !== null && ! filter_var($out['email'], FILTER_VALIDATE_EMAIL)) {
            throw new DirectoryException('"'.$out['email'].'" is not a valid email address.');
        }

        return $out;
    }

    private function resolveOuId(mixed $ouId): ?string
    {
        if ($ouId === null || $ouId === '') {
            return null;
        }
        $ou = DirectoryOu::query()->find((string) $ouId);
        if (! $ou) {
            throw new DirectoryException('That unit does not exist.');
        }

        return $ou->id;
    }

    private function cleanName(string $name, string $label): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 190 || str_contains($name, '/')) {
            throw new DirectoryException($label.' is required, at most 190 characters, and cannot contain "/".');
        }

        return $name;
    }

    public static function newId(): string
    {
        return (string) Str::uuid();
    }
}
