<x-admin-layout title="Account lifecycle" heading="Windows sign-in">
    @php
        $modeLabels = ['off' => 'Off', 'report' => 'Preview only', 'enforce' => 'Make the changes'];
        $kindLabels = [
            'disable' => 'Disable', 'enable' => 'Enable again', 'delete' => 'Delete',
            'orphan' => 'Orphan, no matching person in OpenLDAP', 'disabled_elsewhere' => 'Left alone, disabled in AD by someone else', 'failed' => 'Failed',
            'place' => 'Move to the role OU', 'group_add' => 'Add to group', 'group_remove' => 'Remove from group', 'group_create' => 'Create group',
            'placed_elsewhere' => 'Left alone, someone moved it to another OU',
        ];
        $reasonLabels = [
            'disabled' => 'disabled in OpenLDAP', 'deleted' => 'deleted from OpenLDAP', 'suspended' => 'suspended', 'orphan' => 'no matching person in OpenLDAP',
            'active' => 'active in OpenLDAP again', 'disable' => 'while disabling', 'enable' => 'while enabling', 'delete' => 'while deleting',
            'place' => 'while moving', 'group_add' => 'while adding to the group', 'group_remove' => 'while removing from the group', 'group_create' => 'while creating the group', '/' => 'the managed OU',
        ];
        $stateTones = ['enabled' => 'success', 'disabled' => 'warning', 'missing' => 'neutral', 'deleted' => 'danger'];
        $stateLabels = ['enabled' => 'Enabled', 'disabled' => 'Disabled', 'missing' => 'Not in AD', 'deleted' => 'Deleted'];
        $report = $last ?? null;
    @endphp
    <div class="space-y-5" data-lifecycle>
        @include('admin.identity.logon.partials.subnav', ['title' => 'Account lifecycle', 'description' => 'Samba AD accounts follow OpenLDAP', 'icon' => 'user-check'])
        @include('partials.modern-desk.directory-kit')
        @include('partials.modern-desk.logon-lifecycle')
        <div class="space-y-5" data-dir-classic>

        @if ($s['mode'] !== 'enforce')
            <x-ui.alert tone="warning" data-lifecycle-not-enforcing>
                <p><strong>People who lose access in OpenLDAP still have a working Windows account.</strong></p>
                <p>DMS only reports what it would change. Check a preview, then choose "Make the changes" below.</p>
            </x-ui.alert>
        @endif

        <div class="grid gap-3 md:grid-cols-4">
            <x-ui.stat label="Mode" :value="$modeLabels[$s['mode']] ?? $s['mode']" icon="shield-check" :tone="$s['mode'] === 'enforce' ? null : 'warning'" data-kpi="mode" />
            <x-ui.stat label="AD accounts DMS knows" :value="array_sum($counts)" icon="users" data-kpi="known" />
            <x-ui.stat label="Disabled" :value="$counts['disabled'] ?? 0" icon="user-x" data-kpi="disabled" />
            <x-ui.stat label="Last run" :value="$report && $report['finished_at'] ? \Illuminate\Support\Carbon::parse($report['finished_at'])->diffForHumans() : 'Never'" icon="clock" data-kpi="last" />
        </div>

        @foreach (array_filter(['Last run' => $last, 'Last preview' => $preview]) as $heading => $r)
            <x-ui.card :title="$heading" :icon="$heading === 'Last run' ? 'history' : 'eye'" :description="\Illuminate\Support\Carbon::parse($r['finished_at'] ?? $r['started_at'])->format('Y-m-d H:i')" data-lifecycle-report="{{ $heading === 'Last run' ? 'run' : 'preview' }}">
                @if ($r['aborted'])
                    <x-ui.alert tone="danger"><p>Stopped, nothing was changed in AD.</p><p>{{ $r['aborted'] }}</p></x-ui.alert>
                @else
                    <p class="text-sm">
                        @if ($r['dry_run'])<x-ui.badge tone="info">Preview, nothing was changed</x-ui.badge>@else<x-ui.badge tone="success">Changes made</x-ui.badge>@endif
                    </p>
                    <ul class="mt-3 grid gap-2 md:grid-cols-3 lg:grid-cols-6 text-sm">
                        <li><strong>{{ $r['accounts']['total'] }}</strong> accounts in the managed OU</li>
                        <li><strong>{{ $r['accounts']['in_line'] }}</strong> already in line</li>
                        <li><strong>{{ $r['planned']['disable'] ?? 0 }}</strong> to disable</li>
                        <li><strong>{{ $r['planned']['enable'] ?? 0 }}</strong> to enable again</li>
                        <li><strong>{{ $r['accounts']['orphans'] }}</strong> orphans</li>
                        <li><strong>{{ $r['done']['failed'] }}</strong> failed</li>
                    </ul>
                    @if (($r['role_rules'] ?? 0) > 0 || ! empty($r['planned']['place']) || ! empty($r['planned']['group_add']) || ! empty($r['planned']['group_remove']))
                        <ul class="mt-2 grid gap-2 md:grid-cols-3 lg:grid-cols-6 text-sm" data-lifecycle-roles>
                            <li><strong>{{ $r['role_rules'] ?? 0 }}</strong> role rules in effect</li>
                            <li><strong>{{ $r['planned']['place'] ?? 0 }}</strong> to move to their role OU</li>
                            <li><strong>{{ $r['planned']['group_add'] ?? 0 }}</strong> group additions</li>
                            <li><strong>{{ $r['planned']['group_remove'] ?? 0 }}</strong> group removals</li>
                            <li><strong>{{ $r['accounts']['placed_elsewhere'] ?? 0 }}</strong> left in another OU</li>
                        </ul>
                    @endif
                    @if (! empty($r['placement_aborted']))
                        <x-ui.alert tone="warning" data-placement-aborted><p>Role rules were not applied in this run.</p><p>{{ $r['placement_aborted'] }}</p></x-ui.alert>
                    @endif
                @endif
                @if (! empty($r['changes']))
                    <div class="ds-table-wrap mt-3">
                        <table class="ds-table" data-lifecycle-changes>
                            <thead><tr><th>Account</th><th>What</th><th>Why</th></tr></thead>
                            <tbody>
                                @foreach ($r['changes'] as $c)
                                    @php $c = is_array($c) ? $c : ['kind' => 'note', 'sam' => (string) $c]; @endphp
                                    <tr>
                                        <td><span translate="no">{{ $c['sam'] }}</span></td>
                                        <td>{{ $kindLabels[$c['kind']] ?? $c['kind'] }}</td>
                                        <td>
                                            @if (isset($c['detail']) && isset($reasonLabels[$c['detail']]))
                                                {{ $reasonLabels[$c['detail']] }}
                                            @elseif (isset($c['detail']))
                                                <span translate="no">{{ $c['detail'] }}</span>
                                            @endif
                                            @isset($c['error'])<br><code>{{ $c['error'] }}</code>@endisset
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if (! empty($r['changes_truncated']))<p class="ds-help mt-2">Only the first 200 lines are shown.</p>@endif
                @endif
            </x-ui.card>
        @endforeach

        @if ($canManage)
            <x-ui.card title="Run" icon="play" description="A preview reads OpenLDAP data and the managed OU and changes nothing.">
                <div class="flex flex-wrap items-end gap-3">
                    <form method="POST" action="{{ route('admin.identity.logon.lifecycle.preview') }}">@csrf<x-ui.button type="submit" icon="eye">Preview now</x-ui.button></form>
                    @if ($s['mode'] === 'enforce')
                        <form method="POST" action="{{ route('admin.identity.logon.lifecycle.run') }}">@csrf<x-ui.button type="submit" variant="primary" icon="play">Run now</x-ui.button></form>
                        <details class="text-sm">
                            <summary class="cursor-pointer">Run past the safety limit</summary>
                            <form method="POST" action="{{ route('admin.identity.logon.lifecycle.run') }}" class="mt-2 flex flex-wrap items-end gap-2">
                                @csrf
                                <input type="hidden" name="force" value="1">
                                <x-ui.field label="Type DISABLE to confirm"><input class="ds-input" name="confirm" autocomplete="off" required maxlength="10"></x-ui.field>
                                <x-ui.button type="submit" variant="danger">Run anyway</x-ui.button>
                            </form>
                        </details>
                    @endif
                </div>
            </x-ui.card>
        @endif

        <form method="POST" action="{{ route('admin.identity.logon.lifecycle.update') }}" class="space-y-5">
            @csrf
            <x-ui.card title="What DMS does" icon="settings" description="Only accounts inside the managed OU of the Samba AD connection are touched. Files and Windows profiles are never deleted.">
                <div class="grid gap-3 md:grid-cols-3">
                    <x-ui.field label="Mode" help="Preview only: every run reports what it would change. Make the changes: AD accounts are disabled and enabled.">
                        <select class="ds-select" name="mode" @disabled(! $canManage)>
                            @foreach ($modeLabels as $k => $label)<option value="{{ $k }}" @selected(old('mode', $s['mode']) === $k)>{{ $label }}</option>@endforeach
                        </select>
                    </x-ui.field>
                    <x-ui.field label="Run every (minutes)" help="The longest time a person keeps Windows access after losing it in OpenLDAP is this plus the directory sync interval. DMS also runs right after every successful sync."><input class="ds-input" type="number" name="interval_minutes" min="5" max="1440" value="{{ old('interval_minutes', $s['interval_minutes']) }}" @disabled(! $canManage)></x-ui.field>
                    <x-ui.field label="Newest sync it trusts (hours)" help="If the last OpenLDAP sync is older, or was stopped, DMS changes nothing."><input class="ds-input" type="number" name="max_sync_age_hours" min="1" max="168" value="{{ old('max_sync_age_hours', $s['max_sync_age_hours']) }}" @disabled(! $canManage)></x-ui.field>
                </div>
                <label class="flex items-start gap-2 text-sm mt-3"><input type="hidden" name="reenable" value="0"><input type="checkbox" name="reenable" value="1" @checked(old('reenable', $s['reenable'])) @disabled(! $canManage) class="mt-1"> <span>Enable the account again when the person is active in OpenLDAP again<br><span class="ds-help">Only accounts DMS disabled. An account someone disabled in AD stays disabled.</span></span></label>
                <label class="flex items-start gap-2 text-sm mt-3"><input type="hidden" name="logoff_sessions" value="0"><input type="checkbox" name="logoff_sessions" value="1" @checked(old('logoff_sessions', $s['logoff_sessions'])) @disabled(! $canManage) class="mt-1"> <span>Sign the person out of the computers where they signed in during the last 12 hours<br><span class="ds-help">Needs agent 1.9.0 or newer; older agents are skipped.</span></span></label>
            </x-ui.card>

            <x-ui.card title="Quarantine and deletion" icon="shield-alert">
                <label class="flex items-start gap-2 text-sm"><input type="hidden" name="move_disabled" value="0"><input type="checkbox" name="move_disabled" value="1" @checked(old('move_disabled', $s['move_disabled'])) @disabled(! $canManage) class="mt-1"> <span>Move disabled accounts to a quarantine OU, and back when they are enabled again</span></label>
                <div class="grid gap-3 md:grid-cols-2 mt-3">
                    <x-ui.field label="Quarantine OU" help="Must be inside the managed OU. Empty: OU=Disabled by DMS inside the managed OU."><input class="ds-input font-mono" name="quarantine_ou" maxlength="500" value="{{ old('quarantine_ou', $s['quarantine_ou']) }}" placeholder="OU=Disabled by DMS,OU=DMS Managed Users,DC=example,DC=org" @disabled(! $canManage)></x-ui.field>
                    <x-ui.field label="Delete accounts this many days after the person was deleted" help="0: never delete (recommended). Only accounts DMS disabled. The Windows profile and files are not touched."><input class="ds-input" type="number" name="delete_after_days" min="0" max="3650" value="{{ old('delete_after_days', $s['delete_after_days']) }}" @disabled(! $canManage)></x-ui.field>
                </div>
            </x-ui.card>

            <x-ui.card title="Orphans and safety limits" icon="shield-check">
                <div class="grid gap-3 md:grid-cols-2 lg:grid-cols-4">
                    <x-ui.field label="Orphan accounts" help="Accounts DMS aligned that no person from OpenLDAP matches any more.">
                        <select class="ds-select" name="orphan_action" @disabled(! $canManage)>
                            <option value="report" @selected(old('orphan_action', $s['orphan_action']) === 'report')>Report only</option>
                            <option value="disable" @selected(old('orphan_action', $s['orphan_action']) === 'disable')>Disable after the grace period</option>
                        </select>
                    </x-ui.field>
                    <x-ui.field label="Grace period for orphans (hours)"><input class="ds-input" type="number" name="orphan_grace_hours" min="1" max="720" value="{{ old('orphan_grace_hours', $s['orphan_grace_hours']) }}" @disabled(! $canManage)></x-ui.field>
                    <x-ui.field label="Most accounts per run" help="A run that would disable more stops, unless the share below allows more."><input class="ds-input" type="number" name="max_changes_per_run" min="1" max="100000" value="{{ old('max_changes_per_run', $s['max_changes_per_run']) }}" @disabled(! $canManage)></x-ui.field>
                    <x-ui.field label="Or this share of enabled accounts (%)"><input class="ds-input" type="number" name="max_percent_per_run" min="1" max="100" value="{{ old('max_percent_per_run', $s['max_percent_per_run']) }}" @disabled(! $canManage)></x-ui.field>
                </div>
            </x-ui.card>

            @if ($canManage)
                <div><x-ui.button variant="primary" type="submit" icon="check">Save settings</x-ui.button></div>
            @endif
        </form>

        <x-ui.card title="Accounts" icon="users" flush data-lifecycle-accounts>
            <div class="p-3 flex flex-wrap gap-2">
                <x-ui.button size="sm" :variant="$state === null && $filter === null ? 'primary' : 'ghost'" :href="route('admin.identity.logon.lifecycle')">All</x-ui.button>
                @foreach ($stateLabels as $k => $label)
                    <x-ui.button size="sm" :variant="$state === $k ? 'primary' : 'ghost'" :href="route('admin.identity.logon.lifecycle', ['state' => $k])">{{ $label }}</x-ui.button>
                @endforeach
                <x-ui.button size="sm" :variant="$filter === 'problems' ? 'primary' : 'ghost'" :href="route('admin.identity.logon.lifecycle', ['filter' => 'problems'])">Errors and orphans</x-ui.button>
            </div>
            <div class="ds-table-wrap">
                <table class="ds-table">
                    <thead><tr><th>AD account</th><th>Person</th><th>State</th><th>Why disabled</th><th>Last change</th><th>Problem</th></tr></thead>
                    <tbody>
                        @forelse ($accounts as $a)
                            <tr>
                                <td><span translate="no">{{ $a->sam_account_name }}</span></td>
                                <td>@if ($a->user)<span translate="no">{{ $a->user->display_name ?: $a->user->username }}</span>@else<x-ui.badge tone="warning">Orphan</x-ui.badge>@endif</td>
                                <td><x-ui.badge :tone="$stateTones[$a->state] ?? 'neutral'" :label="$stateLabels[$a->state] ?? $a->state" /></td>
                                <td>{{ $a->disabled_reason ? ($reasonLabels[$a->disabled_reason] ?? $a->disabled_reason) : '-' }}</td>
                                <td>{{ $a->last_changed_at?->format('Y-m-d H:i') ?? '-' }}</td>
                                <td>@if ($a->last_error)<code>{{ $a->last_error }}</code>@else-@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="6"><x-ui.empty icon="users" title="No accounts yet." text="They appear after the first preview or run." /></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-3">{{ $accounts->links() }}</div>
        </x-ui.card>
        </div>
    </div>
</x-admin-layout>
