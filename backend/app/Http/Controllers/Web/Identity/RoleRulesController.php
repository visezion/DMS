<?php

namespace App\Http\Controllers\Web\Identity;

use App\Http\Controllers\Controller;
use App\Models\Identity\DirectoryAdGroup;
use App\Models\Identity\DirectoryAdGroupMember;
use App\Models\Identity\DirectoryGroup;
use App\Models\Identity\DirectoryUser;
use App\Models\Identity\IdentityRoleRule;
use App\Services\Identity\Roles\RoleRuleException;
use App\Services\Identity\Roles\RoleRuleService;
use App\Services\Security\ActionConfirmation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Windows sign-in > Role rules: which OU and which DMS security groups people get in Samba AD, from OpenLDAP data. The account
 * lifecycle applies them (preview first). Privileged rules take effect after the administrator confirms with their password.
 */
class RoleRulesController extends Controller
{
    public function __construct(private readonly RoleRuleService $rules)
    {
    }

    public function index(Request $request): View
    {
        $rules = IdentityRoleRule::query()->orderBy('priority')->orderBy('name')->get();
        $test = null;
        $testName = trim(\App\Support\QueryText::get($request, 'test', ''));
        if ($testName !== '') {
            $person = DirectoryUser::query()->whereRaw('LOWER(username) = ?', [mb_strtolower($testName)])->where('state', '!=', 'deleted')->first();
            if ($person !== null) {
                $effective = $this->rules->effectiveRules();
                $test = ['person' => $person, 'result' => $this->rules->resolve($person, $effective, $this->rules->groupIndex($effective))];
            } else {
                $test = ['person' => null, 'result' => null];
            }
        }
        $edit = $request->query('edit') ? IdentityRoleRule::query()->find($request->query('edit')) : null;

        return view('admin.identity.logon.roles', [
            'rules' => $rules,
            'states' => $rules->mapWithKeys(fn (IdentityRoleRule $r) => [$r->id => $this->rules->state($r)]),
            'edit' => $edit,
            'test' => $test,
            'testName' => $testName,
            'groups' => DirectoryAdGroup::query()->orderBy('name')->get(),
            'memberCounts' => DirectoryAdGroupMember::query()->selectRaw('ad_group_id, count(*) as n')->groupBy('ad_group_id')->pluck('n', 'ad_group_id')->all(),
            'directoryGroups' => DirectoryGroup::query()->orderBy('name')->limit(500)->pluck('name'),
            'attributeNames' => $this->attributeNames(),
            'canManage' => $request->user()->hasPermission('identity.logon.manage'),
            'canApprove' => $request->user()->hasPermission(RoleRuleService::APPROVE_PERMISSION),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        try {
            $data = $this->rules->validate($this->input($request));
            if ($data['privileged']) {
                app(ActionConfirmation::class)->require($request->user(), $request->input('confirm_password'), 'identity.role_rule.save', 'identity_role_rule', (string) ($data['name'] ?? ''));
            }
            $rule = $this->rules->create($this->input($request), $request->user()->id);
            $approved = $rule->privileged && $request->user()->hasPermission(RoleRuleService::APPROVE_PERMISSION);
            if ($approved) {
                $this->rules->approveNow($rule, $request->user());
            }
        } catch (RoleRuleException $e) {
            return back()->withInput()->withErrors(['rule' => $e->getMessage()]);
        }

        return redirect()->route('admin.identity.logon.roles')->with('status', $rule->privileged
            ? ($approved ? 'Rule saved and confirmed with your password. It takes effect at the next account lifecycle run.' : 'Rule saved. Someone with approval rights confirms it with their password before it takes effect.')
            : 'Rule saved. The next account lifecycle run applies it; run a preview to see what changes.');
    }

    public function update(Request $request, IdentityRoleRule $rule): RedirectResponse
    {
        try {
            $data = $this->rules->validate($this->input($request), $rule);
            $needsPassword = $data['privileged'] && ($data['content_sha256'] !== $rule->content_sha256 || $this->rules->state($rule)['status'] !== 'active');
            if ($needsPassword) {
                app(ActionConfirmation::class)->require($request->user(), $request->input('confirm_password'), 'identity.role_rule.save', 'identity_role_rule', (string) $rule->id);
            }
            $rule = $this->rules->update($rule, $this->input($request), $request->user()->id);
            if ($needsPassword && $rule->privileged && $request->user()->hasPermission(RoleRuleService::APPROVE_PERMISSION)) {
                $this->rules->approveNow($rule->refresh(), $request->user());
            }
        } catch (RoleRuleException $e) {
            return back()->withInput()->withErrors(['rule' => $e->getMessage()]);
        }

        return redirect()->route('admin.identity.logon.roles')->with('status', 'Rule saved.');
    }

    public function destroy(Request $request, IdentityRoleRule $rule): RedirectResponse
    {
        $this->rules->delete($rule, $request->user()->id);

        return redirect()->route('admin.identity.logon.roles')->with('status', 'Rule deleted. Group memberships it gave are removed at the next run; the groups and OUs stay.');
    }

    /** A privileged rule that is not in effect (for example one saved before DMS stopped waiting for a second person): confirm it with your password. */
    public function requestApproval(Request $request, IdentityRoleRule $rule): RedirectResponse
    {
        $request->validate(ActionConfirmation::rule());
        app(ActionConfirmation::class)->require($request->user(), $request->input('confirm_password'), 'identity.role_rule.confirm', 'identity_role_rule', (string) $rule->id);
        try {
            if ($request->user()->hasPermission(RoleRuleService::APPROVE_PERMISSION)) {
                $this->rules->approveNow($rule, $request->user(), (string) $request->input('reason', 'Confirmed with the administrator own password'));
            } else {
                $this->rules->requestApproval($rule, $request->user(), (string) $request->input('reason', 'Asked after a password confirmation'));

                return back()->with('status', 'Request sent. Someone with approval rights confirms it with their password.');
            }
        } catch (RoleRuleException $e) {
            return back()->withErrors(['rule' => $e->getMessage()]);
        }

        return back()->with('status', 'Confirmed. The rule takes effect at the next account lifecycle run.');
    }

    public function decide(Request $request, IdentityRoleRule $rule): RedirectResponse
    {
        $request->validate(ActionConfirmation::rule());
        $approve = $request->input('decision') === 'approve';
        app(ActionConfirmation::class)->require($request->user(), $request->input('confirm_password'), 'identity.role_rule.decision', 'identity_role_rule', (string) $rule->id);
        try {
            $this->rules->decide($rule, $request->user(), $approve, (string) $request->input('reason', ''));
        } catch (RoleRuleException $e) {
            return back()->withErrors(['rule' => $e->getMessage()]);
        }

        return back()->with('status', $approve ? 'Approved. The rule takes effect at the next account lifecycle run.' : 'Refused. The rule stays out of effect.');
    }

    /** @return array<string,mixed> */
    private function input(Request $request): array
    {
        $rows = function (string $prefix) use ($request): array {
            $attrs = (array) $request->input($prefix.'_attribute', []);
            $ops = (array) $request->input($prefix.'_op', []);
            $values = (array) $request->input($prefix.'_value', []);
            $out = [];
            foreach ($attrs as $i => $attr) {
                $out[] = ['attribute' => (string) $attr, 'op' => (string) ($ops[$i] ?? 'equals'), 'value' => (string) ($values[$i] ?? '')];
            }

            return $out;
        };

        return [
            'name' => $request->input('name'), 'description' => $request->input('description'), 'priority' => $request->input('priority', 100),
            'enabled' => $request->boolean('enabled'), 'match' => $request->input('match', 'all'),
            'conditions' => $rows('cond'), 'exceptions' => $rows('exc'),
            'target_ou' => (string) $request->input('target_ou', ''), 'ad_groups' => (string) $request->input('ad_groups', ''),
            'privileged' => $request->boolean('privileged'),
        ];
    }

    /** @return list<string> */
    private function attributeNames(): array
    {
        $names = [];
        DirectoryUser::query()->whereNotNull('custom_attributes')->where('source', 'like', 'ldap:%')->limit(200)->pluck('custom_attributes')
            ->each(function ($attrs) use (&$names) {
                foreach (array_keys((array) $attrs) as $k) {
                    if (! str_starts_with((string) $k, 'dms.')) {
                        $names['attr.'.$k] = true;
                    }
                }
            });

        return array_merge(RoleRuleService::ATTRIBUTES, array_keys($names));
    }
}
