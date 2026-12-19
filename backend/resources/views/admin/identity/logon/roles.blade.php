<x-admin-layout title="Role rules" heading="Windows sign-in">
    @php
        $opLabels = ['equals' => 'equals', 'not_equals' => 'not equals', 'contains' => 'contains', 'starts_with' => 'starts with', 'in' => 'is one of', 'has' => 'has the value'];
        $statusTones = ['active' => 'success', 'pending' => 'warning', 'needs_request' => 'warning', 'rejected' => 'danger', 'off' => 'neutral'];
        $statusLabels = ['active' => 'In effect', 'pending' => 'Waiting for approval', 'needs_request' => 'Needs approval', 'rejected' => 'Refused', 'off' => 'Off'];
        $form = $edit;
        $conds = old('cond_attribute') !== null
            ? collect(old('cond_attribute'))->map(fn ($a, $i) => ['attribute' => $a, 'op' => old('cond_op')[$i] ?? 'equals', 'value' => old('cond_value')[$i] ?? ''])->all()
            : ($form?->conditions['conditions'] ?? []);
        $excs = old('exc_attribute') !== null
            ? collect(old('exc_attribute'))->map(fn ($a, $i) => ['attribute' => $a, 'op' => old('exc_op')[$i] ?? 'equals', 'value' => old('exc_value')[$i] ?? ''])->all()
            : ($form?->exceptions ?? []);
        $conds = array_pad($conds, max(4, count($conds) + 1), ['attribute' => '', 'op' => 'equals', 'value' => '']);
        $excs = array_pad($excs, max(2, count($excs) + 1), ['attribute' => '', 'op' => 'equals', 'value' => '']);
        $describe = fn (array $c) => new \Illuminate\Support\HtmlString('<span translate="no">'.e($c['attribute']).'</span> <span>'.e($opLabels[$c['op']] ?? $c['op']).'</span> <span translate="no">'.e($c['value']).'</span>');
    @endphp
    <div class="space-y-5" data-role-rules>
        @include('admin.identity.logon.partials.subnav', ['title' => 'Role rules', 'description' => 'OU and security groups per role in Samba AD', 'icon' => 'users'])
        @include('partials.modern-desk.directory-kit')
        @include('partials.modern-desk.logon-roles')
        <div class="space-y-5" data-dir-classic>

        @php
            $ruleCounts = ['active' => 0, 'waiting' => 0];
            foreach ($rules as $r) { $stt = $states[$r->id]['status'] ?? 'off'; if ($stt === 'active') { $ruleCounts['active']++; } elseif (in_array($stt, ['pending', 'needs_request'], true)) { $ruleCounts['waiting']++; } }
        @endphp
        <div class="grid gap-3 md:grid-cols-4" data-role-summary>
            <x-ui.stat label="Rules" :value="count($rules)" icon="list-checks" />
            <x-ui.stat label="In effect" :value="$ruleCounts['active']" icon="circle-check" />
            <x-ui.stat label="Waiting for approval" :value="$ruleCounts['waiting']" icon="clock" :tone="$ruleCounts['waiting'] > 0 ? 'warning' : null" />
            <x-ui.stat label="DMS security groups" :value="count($groups)" icon="users" />
        </div>

        <x-ui.alert tone="info">
            <p>Rules decide, from OpenLDAP data, which OU inside the managed OU and which DMS security groups a person's Samba AD account gets. Link user Group Policy to those OUs or filter it by those groups, so participants, hosts and staff get different settings on the same PC.</p>
            <p>The account lifecycle applies the rules: run a preview there first. Rules that give administrator rights take effect after you confirm them with your password; every later edit needs a new confirmation.</p>
        </x-ui.alert>

        <x-ui.card title="Rules" icon="list-checks" description="Lowest priority number first. The first matching rule with a target OU decides the OU; the groups of all matching rules are combined." flush data-role-rule-list>
            <div class="ds-table-wrap">
                <table class="ds-table">
                    <thead><tr><th>Priority</th><th>Rule</th><th>When</th><th>Gives</th><th>Status</th>@if ($canManage || $canApprove)<th></th>@endif</tr></thead>
                    <tbody>
                        @forelse ($rules as $rule)
                            @php $st = $states[$rule->id]; @endphp
                            <tr data-role-rule="{{ $rule->id }}">
                                <td>{{ $rule->priority }}</td>
                                <td><strong translate="no">{{ $rule->name }}</strong>@if ($rule->privileged) <x-ui.badge tone="danger">Administrator rights</x-ui.badge>@endif
                                    @if ($rule->description)<br><span class="ds-help" translate="no">{{ $rule->description }}</span>@endif</td>
                                <td class="text-xs">
                                    <span>{{ ($rule->conditions['match'] ?? 'all') === 'any' ? 'Any of:' : 'All of:' }}</span>
                                    <ul>@foreach ($rule->conditions['conditions'] ?? [] as $c)<li>{{ $describe($c) }}</li>@endforeach</ul>
                                    @if (! empty($rule->exceptions))<span>Except:</span><ul>@foreach ($rule->exceptions as $c)<li>{{ $describe($c) }}</li>@endforeach</ul>@endif
                                </td>
                                <td class="text-xs">
                                    @if ($rule->target_ou)<div>OU: <code translate="no">{{ $rule->target_ou }}</code></div>@endif
                                    @if (! empty($rule->ad_groups))<div>Groups: <span translate="no">{{ implode(', ', $rule->ad_groups) }}</span></div>@endif
                                </td>
                                <td><x-ui.badge :tone="$statusTones[$st['status']] ?? 'neutral'" :label="$statusLabels[$st['status']] ?? $st['status']" />
                                    @if ($st['status'] !== 'active' && $st['status'] !== 'off')<br><span class="ds-help">{{ $st['message'] }}</span>@endif
                                    @if ($st['approval']?->decision_note && in_array($st['status'], ['active', 'rejected'], true))<br><span class="ds-help" translate="no">{{ $st['approval']->decision_note }}</span>@endif</td>
                                @if ($canManage || $canApprove)
                                    <td class="text-xs space-y-1">
                                        @if ($canManage)
                                            <x-ui.button size="sm" variant="ghost" icon="pencil" :href="route('admin.identity.logon.roles', ['edit' => $rule->id])">Edit</x-ui.button>
                                            <form method="POST" action="{{ route('admin.identity.logon.roles.destroy', $rule) }}" onsubmit="return confirm('Delete this rule? Group memberships it gave are removed at the next run.')">@csrf<x-ui.button size="sm" variant="ghost" type="submit" icon="trash-2">Delete</x-ui.button></form>
                                            @if (in_array($st['status'], ['needs_request', 'rejected'], true))
                                                <form method="POST" action="{{ route('admin.identity.logon.roles.request', $rule) }}" class="flex flex-wrap gap-1 items-end" data-role-request>
                                                    @csrf
                                                    <input class="ds-input text-xs" name="reason" required minlength="5" maxlength="1000" placeholder="Why these people need these rights">
                                                    <x-ui.confirm-password />
                                                    <x-ui.button size="sm" type="submit">Confirm with your password</x-ui.button>
                                                </form>
                                            @endif
                                        @endif
                                        @if ($canApprove && $st['status'] === 'pending')
                                            <form method="POST" action="{{ route('admin.identity.logon.roles.decide', $rule) }}" class="flex flex-wrap gap-1 items-end" data-role-decide>
                                                @csrf
                                                <span class="ds-help w-full">Asked: <span translate="no">{{ $st['approval']->reason }}</span></span>
                                                <input class="ds-input text-xs" name="reason" required minlength="5" maxlength="1000" placeholder="Your reason">
                                                <x-ui.confirm-password />
                                                <x-ui.button size="sm" variant="primary" type="submit" name="decision" value="approve">Approve</x-ui.button>
                                                <x-ui.button size="sm" variant="danger" type="submit" name="decision" value="reject">Refuse</x-ui.button>
                                            </form>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="6"><x-ui.empty icon="users" title="No rules yet." text="Without rules every account stays in the managed OU and gets no DMS groups." /></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-ui.card>

        <x-ui.card title="Test a person" icon="search" description="What the rules in effect give one person (approved rules only). Nothing is changed.">
            <form method="GET" action="{{ route('admin.identity.logon.roles') }}" class="flex flex-wrap items-end gap-2">
                <x-ui.field label="User name"><input class="ds-input" name="test" value="{{ $testName }}" maxlength="190" required></x-ui.field>
                <x-ui.button type="submit" icon="search">Test</x-ui.button>
            </form>
            @if ($test !== null)
                <div class="mt-3 text-sm" data-role-test>
                    @if ($test['person'] === null)
                        <p>No person with that user name.</p>
                    @else
                        <p><strong translate="no">{{ $test['person']->display_name ?: $test['person']->username }}</strong>@if ($test['person']->state !== 'active') <x-ui.badge tone="warning">Not active: rules are not applied</x-ui.badge>@endif</p>
                        <p>OU: @if ($test['result']['ou'])<code translate="no">{{ $test['result']['ou'] }}</code> (rule <span translate="no">{{ $test['result']['ou_rule'] }}</span>)@else the managed OU itself (no rule gives an OU)@endif</p>
                        <p>Groups: @forelse ($test['result']['groups'] as $g => $ruleName)<span class="inline-block mr-2" translate="no">{{ $g }} ({{ $ruleName }})</span>@empty none @endforelse</p>
                    @endif
                </div>
            @endif
        </x-ui.card>

        @if ($canManage)
            <x-ui.card :title="$form ? 'Edit rule' : 'New rule'" icon="plus" data-role-rule-form>
                <form method="POST" action="{{ $form ? route('admin.identity.logon.roles.update', $form) : route('admin.identity.logon.roles.store') }}" class="space-y-4">
                    @csrf
                    <ol class="ds-steps">
                    <x-ui.step number="1" state="current" title="Name the rule"><div class="space-y-3">
                    <div class="grid gap-3 md:grid-cols-3">
                        <x-ui.field label="Name"><input class="ds-input" name="name" required maxlength="120" value="{{ old('name', $form?->name) }}"></x-ui.field>
                        <x-ui.field label="Priority" help="Lower runs first."><input class="ds-input" type="number" name="priority" min="1" max="100000" value="{{ old('priority', $form?->priority ?? 100) }}"></x-ui.field>
                        <label class="flex items-center gap-2 text-sm mt-6"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $form?->enabled ?? true))> <span>Turned on</span></label>
                    </div>
                    <x-ui.field label="Description (optional)"><input class="ds-input" name="description" maxlength="1000" value="{{ old('description', $form?->description) }}"></x-ui.field>
                    </div></x-ui.step>

                    <x-ui.step number="2" state="current" title="Choose who it applies to"><div class="space-y-3">
                    <div>
                        <div class="flex flex-wrap items-center gap-2 text-sm mb-2">
                            <strong>When</strong>
                            <select class="ds-select" name="match">
                                <option value="all" @selected(old('match', $form?->conditions['match'] ?? 'all') === 'all')>all of these are true</option>
                                <option value="any" @selected(old('match', $form?->conditions['match'] ?? 'all') === 'any')>any of these is true</option>
                            </select>
                        </div>
                        @foreach ($conds as $c)
                            <div class="flex flex-wrap gap-2 mb-2">
                                <input class="ds-input font-mono" name="cond_attribute[]" list="role-attributes" value="{{ $c['attribute'] }}" maxlength="70">
                                <select class="ds-select" name="cond_op[]">@foreach ($opLabels as $k => $label)<option value="{{ $k }}" @selected($c['op'] === $k)>{{ $label }}</option>@endforeach</select>
                                <input class="ds-input" name="cond_value[]" value="{{ $c['value'] }}" maxlength="500">
                            </div>
                        @endforeach
                        <p class="ds-help">group: a synced directory group (nested membership counts). username, department, title, location, employee_id, email, ou, or attr.&lt;name&gt; for an extra attribute the directory source copies. "has the value" checks one value of an attribute with several values.</p>
                    </div>

                    <div>
                        <strong class="text-sm">Except when any of these is true (optional)</strong>
                        @foreach ($excs as $c)
                            <div class="flex flex-wrap gap-2 mt-2">
                                <input class="ds-input font-mono" name="exc_attribute[]" list="role-attributes" value="{{ $c['attribute'] }}" maxlength="70">
                                <select class="ds-select" name="exc_op[]">@foreach ($opLabels as $k => $label)<option value="{{ $k }}" @selected($c['op'] === $k)>{{ $label }}</option>@endforeach</select>
                                <input class="ds-input" name="exc_value[]" value="{{ $c['value'] }}" maxlength="500">
                            </div>
                        @endforeach
                    </div>

                    </div></x-ui.step>

                    <x-ui.step number="3" state="current" title="Choose what they get"><div class="space-y-3">
                    <div class="grid gap-3 md:grid-cols-2">
                        <x-ui.field label="Target OU inside the managed OU" help="Levels separated by /, for example Participants/Team 1. DMS creates the OUs. Empty: the rule does not move anybody."><input class="ds-input" name="target_ou" maxlength="500" value="{{ old('target_ou', $form?->target_ou) }}"></x-ui.field>
                        <x-ui.field label="DMS security groups" help="Comma-separated. Created in OU=DMS Groups. Built-in AD groups are refused."><input class="ds-input" name="ad_groups" maxlength="1000" list="role-ad-groups" value="{{ old('ad_groups', implode(', ', $form?->ad_groups ?? [])) }}"></x-ui.field>
                    </div>
                    <label class="flex items-start gap-2 text-sm"><input type="hidden" name="privileged" value="0"><input type="checkbox" name="privileged" value="1" @checked(old('privileged', $form?->privileged)) class="mt-1">
                        <span>This rule gives administrator rights (for example its group is made a local administrator through Group Policy)<br><span class="ds-help">You confirm it with your password (again after every edit), and it must require a named directory group or list the people. Groups whose name contains admin, operator, owner, root or sudo are always treated this way.</span></span></label>

                    </div></x-ui.step>

                    <x-ui.step number="4" state="current" title="Confirm"><div class="space-y-3">
                    <x-ui.field label="Confirm with your password" help="Needed when the rule gives administrator rights, and again after every edit of such a rule."><input class="ds-input" type="password" name="confirm_password" autocomplete="current-password"></x-ui.field>
                    @error('confirm_password')<p class="text-xs text-red-700">{{ $message }}</p>@enderror

                    </div></x-ui.step>
                    </ol>

                    <div class="flex gap-2">
                        <x-ui.button variant="primary" type="submit" icon="check">Save rule</x-ui.button>
                        @if ($form)<x-ui.button variant="ghost" :href="route('admin.identity.logon.roles')">Cancel</x-ui.button>@endif
                    </div>
                    <datalist id="role-attributes">@foreach ($attributeNames as $a)<option value="{{ $a }}">@endforeach</datalist>
                    <datalist id="role-ad-groups">@foreach ($groups as $g)<option value="{{ $g->name }}">@endforeach</datalist>
                </form>
            </x-ui.card>
        @endif

        <x-ui.card title="DMS security groups" icon="users" description="Groups DMS created in OU=DMS Groups for the rules. DMS removes only the members it added; members someone added by hand stay. Groups are never deleted." flush data-role-groups>
            <div class="ds-table-wrap">
                <table class="ds-table">
                    <thead><tr><th>Group</th><th>Members DMS added</th><th>Administrator rights</th><th>Last used</th></tr></thead>
                    <tbody>
                        @forelse ($groups as $g)
                            <tr>
                                <td><span translate="no">{{ $g->name }}</span><br><code class="text-xs" translate="no">{{ $g->dn }}</code></td>
                                <td>{{ $memberCounts[$g->id] ?? 0 }}</td>
                                <td>@if ($g->privileged)<x-ui.badge tone="danger">Yes</x-ui.badge>@else-@endif</td>
                                <td>{{ $g->last_seen_at?->format('Y-m-d H:i') ?? '-' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4">None yet. They are created at the first account lifecycle run with rules.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-ui.card>
        </div>
    </div>
</x-admin-layout>
