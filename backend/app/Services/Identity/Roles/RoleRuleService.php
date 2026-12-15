<?php

namespace App\Services\Identity\Roles;

use App\Models\ApprovalRequest;
use App\Models\Identity\DirectoryGroup;
use App\Models\Identity\DirectoryUser;
use App\Models\Identity\IdentityRoleRule;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Identity\DirectoryService;
use Illuminate\Support\Collection;

/**
 * Role rules decide, from OpenLDAP data, which OU inside the managed OU and which DMS security groups a person's Samba AD account
 * gets, so that per-role user GPOs (participants, hosts, staff) apply on the same PC. The account lifecycle applies them.
 *
 *  - Rules are evaluated in priority order (lowest number first). The first matching rule with a target OU decides the OU; the
 *    groups of every matching rule are combined. A rule whose exceptions match is skipped for that person.
 *  - Conditions use the person's fields, extra directory attributes (attr.<name>), the user name and membership of synced
 *    directory groups (group, nested membership included).
 *  - DMS only creates and changes groups in OU=DMS Groups. Built-in AD group names are refused, so a rule can never add anybody
 *    to Domain Admins, Administrators or another built-in group.
 *  - Privileged rules (marked by the administrator, or using a group whose name suggests administrator rights, or a group another
 *    privileged rule uses) take effect only after the administrator confirmed that exact content with their own password; any
 *    edit needs a new password confirmation. They must require a named directory group or name the people: an attribute alone (title = admin)
 *    never grants administrator rights.
 */
class RoleRuleService
{
    public const REQUEST_TYPE = 'identity_role_rule';
    public const APPROVE_PERMISSION = 'identity.roles.approve';
    public const ATTRIBUTES = ['group', 'username', 'department', 'title', 'location', 'employee_id', 'email', 'ou'];
    public const OPS = ['equals', 'not_equals', 'contains', 'starts_with', 'in', 'has'];
    public const MAX_GROUPS = 10;
    public const MAX_OU_DEPTH = 5;
    private const PENDING_DAYS = 14;
    /** Names of AD built-in and well-known groups (lower case); DMS never creates or fills a group with one of these names. */
    public const PROTECTED_GROUPS = [
        'administrators', 'domain admins', 'enterprise admins', 'schema admins', 'account operators', 'server operators',
        'backup operators', 'print operators', 'group policy creator owners', 'dnsadmins', 'dnsupdateproxy', 'cert publishers',
        'domain controllers', 'read-only domain controllers', 'enterprise read-only domain controllers', 'key admins',
        'enterprise key admins', 'protected users', 'cloneable domain controllers', 'domain users', 'domain guests',
        'domain computers', 'users', 'guests', 'remote desktop users', 'remote management users', 'network configuration operators',
        'cryptographic operators', 'distributed com users', 'event log readers', 'hyper-v administrators', 'access control assistance operators',
        'storage replica administrators', 'ras and ias servers', 'allowed rodc password replication group',
        'denied rodc password replication group', 'windows authorization access group', 'terminal server license servers',
        'incoming forest trust builders', 'pre-windows 2000 compatible access', 'performance monitor users', 'performance log users',
        'iis_iusrs', 'replicator', 'certificate service dcom access', 'dms-password-policy', 'dms openldap password policy',
    ];
    private const PRIVILEGED_NAME = '/admin|operator|owner|root|sudo|privileg/i';

    public function __construct(
        private readonly DirectoryService $directory,
        private readonly AuditLogger $audit,
    ) {
    }

    // ---------------------------------------------------------------- editing

    /**
     * Checks and normalises what the form sent. Throws RoleRuleException with a message for the administrator.
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function validate(array $input, ?IdentityRoleRule $existing = null): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new RoleRuleException('Give the rule a name (at most 120 characters).');
        }
        $priority = (int) ($input['priority'] ?? 100);
        if ($priority < 1 || $priority > 100000) {
            throw new RoleRuleException('The priority is a number from 1 to 100000 (lower runs first).');
        }
        $conditions = $this->conditions($input['conditions'] ?? [], (($input['match'] ?? 'all') === 'any') ? 'any' : 'all');
        if ($conditions['conditions'] === []) {
            throw new RoleRuleException('A rule needs at least one condition, for example attr.eduPersonAffiliation has student.');
        }
        $exceptions = $this->conditions($input['exceptions'] ?? [], 'any')['conditions'];
        $targetOu = self::normaliseOuPath((string) ($input['target_ou'] ?? ''));
        $groups = self::groupNames($input['ad_groups'] ?? []);
        if ($targetOu === null && $groups === []) {
            throw new RoleRuleException('Choose a target OU, groups, or both. Otherwise the rule does nothing.');
        }

        $privileged = (bool) ($input['privileged'] ?? false) || $this->groupsArePrivileged($groups, $existing?->id);
        if ($privileged) {
            $explicit = array_filter($conditions['conditions'], fn ($c) => in_array($c['attribute'], ['group', 'username'], true) && in_array($c['op'], ['equals', 'in', 'has'], true));
            if ($conditions['match'] !== 'all' || $explicit === []) {
                throw new RoleRuleException('This rule gives administrator rights (it is marked privileged, or one of its groups is). Such a rule must require membership of a named directory group or list the people (user name in ...), with "all of" the conditions. An attribute alone, such as title = admin, is not enough.');
            }
        } else {
            $clash = $this->privilegedGroupsUsedElsewhere($groups, $existing?->id);
            if ($clash !== []) {
                throw new RoleRuleException('The group '.implode(', ', $clash).' is used by a privileged rule. Mark this rule privileged too (it then needs a password confirmation) or use another group.');
            }
        }

        $data = [
            'name' => $name,
            'description' => mb_substr(trim((string) ($input['description'] ?? '')), 0, 1000) ?: null,
            'priority' => $priority,
            'enabled' => (bool) ($input['enabled'] ?? true),
            'conditions' => $conditions,
            'exceptions' => $exceptions === [] ? null : $exceptions,
            'target_ou' => $targetOu,
            'ad_groups' => $groups === [] ? null : $groups,
            'privileged' => $privileged,
        ];
        $data['content_sha256'] = self::hash($data);

        return $data;
    }

    /** @param array<string,mixed> $input */
    public function create(array $input, ?int $actor): IdentityRoleRule
    {
        $data = $this->validate($input);
        $rule = IdentityRoleRule::query()->create($data + ['created_by' => $actor, 'updated_by' => $actor]);
        $this->audit->log('identity.role_rule.created', 'identity_role_rule', $rule->id, null, $this->auditView($rule), $actor);

        return $rule;
    }

    /** @param array<string,mixed> $input */
    public function update(IdentityRoleRule $rule, array $input, ?int $actor): IdentityRoleRule
    {
        $before = $this->auditView($rule);
        $data = $this->validate($input, $rule);
        $changed = $data['content_sha256'] !== $rule->content_sha256;
        $rule->forceFill($data + ['updated_by' => $actor])->save();
        if ($changed) {
            // A pending request was for the old content; it can no longer be decided.
            ApprovalRequest::query()->where('request_type', self::REQUEST_TYPE)->where('request_ref_id', $rule->id)->where('status', 'pending')
                ->update(['status' => 'invalidated', 'decided_at' => now(), 'decision_note' => 'The rule was changed after the request.']);
        }
        $this->audit->log('identity.role_rule.updated', 'identity_role_rule', $rule->id, $before, $this->auditView($rule), $actor);

        return $rule;
    }

    public function delete(IdentityRoleRule $rule, ?int $actor): void
    {
        $before = $this->auditView($rule);
        ApprovalRequest::query()->where('request_type', self::REQUEST_TYPE)->where('request_ref_id', $rule->id)->where('status', 'pending')
            ->update(['status' => 'invalidated', 'decided_at' => now(), 'decision_note' => 'The rule was deleted.']);
        $rule->delete();
        $this->audit->log('identity.role_rule.deleted', 'identity_role_rule', $rule->id, $before, null, $actor);
    }

    // ---------------------------------------------------------------- approval of privileged rules

    /**
     * @return array{status:string,approval:?ApprovalRequest,message:string}
     *  status: off, active, needs_request, pending, rejected
     */
    public function state(IdentityRoleRule $rule): array
    {
        if (! $rule->enabled) {
            return ['status' => 'off', 'approval' => null, 'message' => 'Turned off.'];
        }
        if (! $rule->privileged) {
            return ['status' => 'active', 'approval' => null, 'message' => 'In effect.'];
        }
        $latest = ApprovalRequest::query()->where('request_type', self::REQUEST_TYPE)->where('request_ref_id', $rule->id)
            ->where('content_sha256', $rule->content_sha256)->orderByDesc('created_at')->first();
        if ($latest === null || in_array($latest->status, ['invalidated', 'expired'], true)) {
            return ['status' => 'needs_request', 'approval' => $latest, 'message' => 'Not in effect: confirm this rule with your password.'];
        }
        if ($latest->status === 'pending') {
            if ($latest->expires_at !== null && $latest->expires_at->isPast()) {
                $latest->update(['status' => 'expired']);

                return ['status' => 'needs_request', 'approval' => $latest, 'message' => 'The approval request expired. Ask again.'];
            }

            return ['status' => 'pending', 'approval' => $latest, 'message' => 'Not in effect: waiting for a password confirmation.'];
        }
        if ($latest->status === 'approved') {
            return ['status' => 'active', 'approval' => $latest, 'message' => 'In effect, approved.'];
        }

        return ['status' => 'rejected', 'approval' => $latest, 'message' => 'Not in effect: the approval was refused. Change the rule or ask again.'];
    }

    public function requestApproval(IdentityRoleRule $rule, User $requester, string $reason): ApprovalRequest
    {
        $reason = $this->reason($reason);
        $state = $this->state($rule);
        if (! $rule->privileged) {
            throw new RoleRuleException('This rule gives no administrator rights, so it needs no approval.');
        }
        if (in_array($state['status'], ['pending', 'active'], true)) {
            throw new RoleRuleException($state['status'] === 'pending' ? 'There is already a request waiting for a password confirmation.' : 'This rule is already approved.');
        }
        $approval = ApprovalRequest::query()->create([
            'request_type' => self::REQUEST_TYPE, 'request_ref_id' => $rule->id, 'risk_level' => 'high', 'reason' => $reason,
            'requested_by' => $requester->id, 'required_role' => self::APPROVE_PERMISSION, 'status' => 'pending',
            'expires_at' => now()->addDays(self::PENDING_DAYS), 'content_sha256' => $rule->content_sha256,
        ]);
        $this->audit->log('identity.role_rule.approval_requested', 'identity_role_rule', $rule->id, null, ['reason' => $reason] + $this->auditView($rule), $requester->id);

        return $approval;
    }

    /**
     * One step for the acting admin: records the request (audit trail) and approves it in their name, so the rule takes effect
     * at once. The caller has already checked the admin's password (ActionConfirmation). Any later edit invalidates it again.
     */
    public function approveNow(IdentityRoleRule $rule, User $admin, string $reason = 'Confirmed with the administrator own password'): ApprovalRequest
    {
        if (! $admin->hasPermission(self::APPROVE_PERMISSION)) {
            throw new RoleRuleException('You need the "'.self::APPROVE_PERMISSION.'" permission to put a privileged role rule into effect.');
        }
        $state = $this->state($rule);
        if (! $rule->privileged || $state['status'] === 'active') {
            throw new RoleRuleException('This rule needs no confirmation.');
        }
        if ($state['status'] !== 'pending') {
            $this->requestApproval($rule, $admin, $reason);
        }
        $approval = $this->state($rule)['approval'];
        if ($approval === null) {
            throw new RoleRuleException('There is no request waiting for a decision.');
        }
        $approval->update(['status' => 'approved', 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => $this->reason($reason), 'expires_at' => null]);
        $this->audit->log('identity.role_rule.approved', 'identity_role_rule', $rule->id, ['status' => 'pending'], ['status' => 'approved', 'reason' => $reason, 'confirmation' => 'password'] + $this->auditView($rule), $admin->id);

        return $approval->refresh();
    }

    public function decide(IdentityRoleRule $rule, User $decider, bool $approve, string $reason): ApprovalRequest
    {
        if (! $decider->hasPermission(self::APPROVE_PERMISSION)) {
            throw new RoleRuleException('You need the "'.self::APPROVE_PERMISSION.'" permission to decide on privileged role rules.');
        }
        $reason = $this->reason($reason);
        $state = $this->state($rule);
        if ($state['status'] !== 'pending' || $state['approval'] === null) {
            throw new RoleRuleException('There is no request waiting for a decision.');
        }
        $approval = $state['approval'];
        $approval->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $decider->id, 'decided_at' => now(), 'decision_note' => $reason, 'expires_at' => null]);
        $this->audit->log($approve ? 'identity.role_rule.approved' : 'identity.role_rule.rejected', 'identity_role_rule', $rule->id, ['status' => 'pending'], ['status' => $approval->status, 'reason' => $reason] + $this->auditView($rule), $decider->id);

        return $approval->refresh();
    }

    // ---------------------------------------------------------------- evaluation

    /**
     * The rules in effect (enabled; privileged ones approved for their exact content), in evaluation order.
     *
     * @return Collection<int,IdentityRoleRule>
     */
    public function effectiveRules(): Collection
    {
        return IdentityRoleRule::query()->where('enabled', true)->orderBy('priority')->orderBy('name')->get()
            ->filter(fn (IdentityRoleRule $r) => $this->state($r)['status'] === 'active')->values();
    }

    /**
     * Prepares evaluation for many people: effective membership of every directory group a rule names, computed once.
     *
     * @param  Collection<int,IdentityRoleRule>  $rules
     * @return array<string,array<string,true>> lower-case group name => user ids
     */
    public function groupIndex(Collection $rules): array
    {
        $names = [];
        foreach ($rules as $rule) {
            foreach (array_merge($rule->conditions['conditions'] ?? [], $rule->exceptions ?? []) as $c) {
                if ($c['attribute'] === 'group') {
                    foreach ($c['op'] === 'in' ? explode(',', (string) $c['value']) : [(string) $c['value']] as $v) {
                        $names[mb_strtolower(trim($v))] = true;
                    }
                }
            }
        }
        $index = [];
        foreach (array_keys($names) as $name) {
            $index[$name] = [];
            foreach (DirectoryGroup::query()->whereRaw('LOWER(name) = ?', [$name])->pluck('id') as $gid) {
                foreach ($this->directory->effectiveUserIds((string) $gid) as $uid) {
                    $index[$name][$uid] = true;
                }
            }
        }

        return $index;
    }

    /**
     * What the rules give one person: the relative target OU path (null: no rule decides it), the groups, and which rule gave each.
     *
     * @param  Collection<int,IdentityRoleRule>  $rules  effectiveRules()
     * @param  array<string,array<string,true>>  $groupIndex  groupIndex()
     * @return array{ou:?string,ou_rule:?string,groups:array<string,string>}  groups: name => rule name
     */
    public function resolve(DirectoryUser $user, Collection $rules, array $groupIndex): array
    {
        $out = ['ou' => null, 'ou_rule' => null, 'groups' => []];
        foreach ($rules as $rule) {
            if (! $this->matches($user, $rule->conditions['conditions'] ?? [], $rule->conditions['match'] ?? 'all', $groupIndex)) {
                continue;
            }
            if (($rule->exceptions ?? []) !== [] && $this->matches($user, $rule->exceptions, 'any', $groupIndex)) {
                continue;
            }
            if ($out['ou'] === null && $rule->target_ou !== null && $rule->target_ou !== '') {
                $out['ou'] = $rule->target_ou;
                $out['ou_rule'] = $rule->name;
            }
            foreach ($rule->ad_groups ?? [] as $g) {
                $out['groups'][$g] ??= $rule->name;
            }
        }

        return $out;
    }

    /**
     * @param  list<array{attribute:string,op:string,value:string}>  $conditions
     * @param  array<string,array<string,true>>  $groupIndex
     */
    public function matches(DirectoryUser $user, array $conditions, string $match, array $groupIndex): bool
    {
        if ($conditions === []) {
            return false;
        }
        foreach ($conditions as $c) {
            $ok = $this->condition($user, $c, $groupIndex);
            if ($match === 'any' && $ok) {
                return true;
            }
            if ($match !== 'any' && ! $ok) {
                return false;
            }
        }

        return $match !== 'any';
    }

    /** "Participants/Team 1" + managed OU -> "OU=Team 1,OU=Participants,<managed>". */
    public static function ouDn(string $path, string $managedOu): string
    {
        $dn = $managedOu;
        foreach (explode('/', $path) as $segment) {
            $dn = 'OU='.self::escapeRdn($segment).','.$dn;
        }

        return $dn;
    }

    /** Escapes a value for use in an RDN (RFC 4514). */
    public static function escapeRdn(string $value): string
    {
        $value = str_replace(['\\', ',', '+', '"', '<', '>', ';', '='], ['\\\\', '\\,', '\\+', '\\"', '\\<', '\\>', '\\;', '\\='], $value);
        if (str_starts_with($value, '#') || str_starts_with($value, ' ')) {
            $value = '\\'.$value;
        }

        return str_ends_with($value, ' ') ? substr($value, 0, -1).'\\ ' : $value;
    }

    /** "/Participants / Team 1/" -> "Participants/Team 1"; '' -> null. Throws on unusable names. */
    public static function normaliseOuPath(string $path): ?string
    {
        $segments = array_values(array_filter(array_map('trim', explode('/', $path)), fn ($s) => $s !== ''));
        if ($segments === []) {
            return null;
        }
        if (count($segments) > self::MAX_OU_DEPTH) {
            throw new RoleRuleException('The target OU can be at most '.self::MAX_OU_DEPTH.' levels deep.');
        }
        foreach ($segments as $s) {
            if (mb_strlen($s) > 64 || preg_match('/[\x00-\x1f"\\\\<>;=+,#]/u', $s) === 1) {
                throw new RoleRuleException('OU names are at most 64 characters, without , + = " \\ < > ; or #. Separate levels with /, for example Participants/Team 1.');
            }
            if (in_array(mb_strtolower($s), ['disabled by dms', 'dms groups'], true) && count($segments) === 1) {
                throw new RoleRuleException('"'.$s.'" is used by DMS itself. Choose another OU name.');
            }
        }

        return implode('/', $segments);
    }

    /**
     * @param  mixed  $input  list or comma/new-line separated text
     * @return list<string>
     */
    public static function groupNames(mixed $input): array
    {
        $items = is_array($input) ? $input : preg_split('/[\r\n,;]+/', (string) $input);
        $out = [];
        foreach ($items ?: [] as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/', $name) !== 1 || str_ends_with($name, '.') || str_ends_with($name, ' ')) {
                throw new RoleRuleException('Group names are 1 to 64 letters, digits, spaces, dots, dashes or underscores ("'.$name.'" is not).');
            }
            if (in_array(mb_strtolower($name), self::PROTECTED_GROUPS, true)) {
                throw new RoleRuleException('"'.$name.'" is a built-in Active Directory group. DMS never adds people to built-in groups; use a DMS group and grant it rights through Group Policy.');
            }
            $out[mb_strtolower($name)] = $name;
        }
        if (count($out) > self::MAX_GROUPS) {
            throw new RoleRuleException('A rule can give at most '.self::MAX_GROUPS.' groups.');
        }

        return array_values($out);
    }

    public static function looksPrivileged(string $groupName): bool
    {
        return preg_match(self::PRIVILEGED_NAME, $groupName) === 1;
    }

    /**
     * The approved content: who matches and what they get. Name, description, priority (it only orders the OU choice) and turning
     * the rule off and on again do not need a new approval.
     *
     * @param  array<string,mixed>  $data
     */
    public static function hash(array $data): string
    {
        $content = ['conditions' => $data['conditions'], 'exceptions' => $data['exceptions'] ?? null,
            'target_ou' => $data['target_ou'] ?? null, 'ad_groups' => $data['ad_groups'] ?? null, 'privileged' => (bool) $data['privileged']];

        return hash('sha256', json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    // ---------------------------------------------------------------- internals

    /**
     * @return array{match:string,conditions:list<array{attribute:string,op:string,value:string}>}
     */
    private function conditions(mixed $rows, string $match): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $c) {
            $attr = trim((string) ($c['attribute'] ?? ''));
            $op = (string) ($c['op'] ?? 'equals');
            $value = trim((string) ($c['value'] ?? ''));
            if ($attr === '' && $value === '') {
                continue;
            }
            if (! in_array($attr, self::ATTRIBUTES, true) && preg_match('/^attr\.[A-Za-z][A-Za-z0-9-]{0,63}$/', $attr) !== 1) {
                throw new RoleRuleException('Conditions can use: '.implode(', ', self::ATTRIBUTES).' or attr.<name> for a directory attribute.');
            }
            if (! in_array($op, self::OPS, true)) {
                throw new RoleRuleException('Unknown comparison "'.$op.'".');
            }
            if ($value === '' || mb_strlen($value) > 500) {
                throw new RoleRuleException('Every condition needs a value (at most 500 characters).');
            }
            $out[] = ['attribute' => $attr, 'op' => $op, 'value' => $value];
        }
        if (count($out) > 20) {
            throw new RoleRuleException('At most 20 conditions per rule.');
        }

        return ['match' => $match, 'conditions' => $out];
    }

    /**
     * @param  array{attribute:string,op:string,value:string}  $c
     * @param  array<string,array<string,true>>  $groupIndex
     */
    private function condition(DirectoryUser $user, array $c, array $groupIndex): bool
    {
        $expected = mb_strtolower(trim((string) $c['value']));
        $list = array_values(array_filter(array_map(fn ($v) => mb_strtolower(trim($v)), explode(',', (string) $c['value'])), fn ($v) => $v !== ''));
        if ($c['attribute'] === 'group') {
            $in = fn (string $name) => isset($groupIndex[$name][$user->id]);

            return match ($c['op']) {
                'equals', 'has' => $in($expected),
                'not_equals' => ! $in($expected),
                'in' => array_filter($list, $in) !== [],
                'contains' => array_filter(array_keys($groupIndex), fn ($n) => str_contains($n, $expected) && $in($n)) !== [],
                'starts_with' => array_filter(array_keys($groupIndex), fn ($n) => str_starts_with($n, $expected) && $in($n)) !== [],
                default => false,
            };
        }
        $actual = mb_strtolower(match (true) {
            $c['attribute'] === 'ou' => (string) ($user->ou_id ? \App\Models\Identity\DirectoryOu::query()->whereKey($user->ou_id)->value('path') : ''),
            str_starts_with($c['attribute'], 'attr.') => DirectoryService::customAttribute($user, substr($c['attribute'], 5)),
            default => (string) ($user->{$c['attribute']} ?? ''),
        });

        return match ($c['op']) {
            'equals' => $actual === $expected,
            'not_equals' => $actual !== $expected,
            'contains' => $expected !== '' && str_contains($actual, $expected),
            'starts_with' => $expected !== '' && str_starts_with($actual, $expected),
            'in' => in_array($actual, $list, true),
            'has' => in_array($expected, array_map('trim', preg_split('/[,;]/', $actual) ?: []), true),
            default => false,
        };
    }

    /** @param list<string> $groups */
    private function groupsArePrivileged(array $groups, ?string $exceptRuleId): bool
    {
        foreach ($groups as $g) {
            if (self::looksPrivileged($g)) {
                return true;
            }
        }

        return $this->privilegedGroupsUsedElsewhere($groups, $exceptRuleId) !== [];
    }

    /**
     * @param  list<string>  $groups
     * @return list<string>
     */
    private function privilegedGroupsUsedElsewhere(array $groups, ?string $exceptRuleId): array
    {
        if ($groups === []) {
            return [];
        }
        $wanted = array_map('mb_strtolower', $groups);
        $clash = [];
        foreach (IdentityRoleRule::query()->where('privileged', true)->when($exceptRuleId, fn ($q) => $q->where('id', '!=', $exceptRuleId))->get() as $other) {
            foreach ($other->ad_groups ?? [] as $g) {
                if (in_array(mb_strtolower($g), $wanted, true)) {
                    $clash[$g] = $g;
                }
            }
        }

        return array_values($clash);
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new RoleRuleException('Write a reason (at least 5 characters). It is stored with the decision.');
        }

        return mb_substr($reason, 0, 1000);
    }

    /** @return array<string,mixed> */
    private function auditView(IdentityRoleRule $rule): array
    {
        return ['name' => $rule->name, 'priority' => $rule->priority, 'enabled' => $rule->enabled, 'conditions' => $rule->conditions, 'exceptions' => $rule->exceptions,
            'target_ou' => $rule->target_ou, 'ad_groups' => $rule->ad_groups, 'privileged' => $rule->privileged, 'content_sha256' => $rule->content_sha256];
    }
}
