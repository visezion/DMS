@php
    use App\Services\Lockdown\LockdownText;

    $byMode = collect($devices)->groupBy('mode')->map->count();
    $readyDevices = collect($devices)->where('ready', true)->count();
    $dmsWarn = collect($devices)->filter(fn ($d) => $d['dms_would_block'] > 0 || $d['dms_blocked'] > 0)->count();
    $canAllow = $can['audit'] || $can['enforce'];
@endphp
<x-lockdown.page title="Application control" description="Control which programs may run" help="Decide which programs may run on the PCs. DMS first watches without blocking, you approve the apps you need, then you turn blocking on.">
    @include('partials.modern-desk.lockdown-index')
    <div class="space-y-5" data-gl-classic>
    @php
        $heroTone = $dmsWarn > 0 ? 'danger' : (($byMode['enforce'] ?? 0) > 0 ? 'success' : (($byMode['audit'] ?? 0) > 0 ? 'accent' : 'neutral'));
        $heroIcon = $dmsWarn > 0 ? 'triangle-alert' : (($byMode['enforce'] ?? 0) > 0 ? 'shield-check' : (($byMode['audit'] ?? 0) > 0 ? 'eye' : 'app-window'));
    @endphp
    <x-ui.hero :tone="$heroTone" :icon="$heroIcon" :title="$dmsWarn > 0 ? 'DMS would be blocked on some PCs' : (($byMode['enforce'] ?? 0) > 0 ? 'Blocking is on' : (($byMode['audit'] ?? 0) > 0 ? 'Learning what your PCs run' : 'Application control is not set up'))" :text="$dmsWarn > 0 ? 'Fix this before you turn blocking on.' : (($byMode['enforce'] ?? 0) > 0 ? 'Unapproved programs are blocked on the PCs that enforce.' : (($byMode['audit'] ?? 0) > 0 ? 'Nothing is blocked yet. Approve the apps you need, then turn blocking on.' : 'Create the audit policy under Policies to start learning what your PCs run.'))" data-lockdown-hero>
        <div class="flex flex-wrap gap-2">
            <x-ui.button variant="primary" icon="list-checks" :href="route('admin.lockdown.policies')">Policies</x-ui.button>
            @if (count($apps) > 0)<x-ui.button icon="app-window" href="#apps-to-approve">Apps to approve</x-ui.button>@endif
        </div>
    </x-ui.hero>

    <section class="ds-stats" aria-label="Counts">
        <div data-count="audit"><x-ui.stat label="Learning (audit)" icon="eye" :value="number_format($byMode['audit'] ?? 0)" hint="Nothing is blocked yet" /></div>
        <div data-count="enforce"><x-ui.stat label="Enforcing" icon="shield-check" :value="number_format($byMode['enforce'] ?? 0)" hint="Unapproved programs are blocked" /></div>
        <div data-count="ready"><x-ui.stat label="Ready to enforce" icon="circle-check" :value="number_format($readyDevices)" hint="Audit finished, nothing of DMS affected" /></div>
        <div data-count="dms"><x-ui.stat label="DMS would be blocked" icon="triangle-alert" :value="number_format($dmsWarn)" hint="Fix before enforcing" :tone="$dmsWarn > 0 ? 'danger' : null" /></div>
    </section>

    @include('admin.lockdown.partials.approvals', ['approvals' => $approvals, 'can' => $can, 'userId' => $userId])

    <x-ui.card title="Apps to approve" description="Programs the PCs would have blocked, most PCs first. Allow the ones your users need; the rest stay blocked once you enforce." icon="app-window" id="apps-to-approve" data-apps-section>
        @if (count($apps) === 0)
            <x-ui.empty icon="circle-check" title="Nothing to approve right now" text="When a PC in audit starts a program that is not part of Windows, not signed by Microsoft and not yet allowed, it shows up here." />
        @else
            <ul class="space-y-3">
                @foreach ($apps as $app)
                    @php $policyOptions = $app['policy_ids']; @endphp
                    <li class="rounded-xl border p-3" style="border-color: var(--ds-border)" data-app-row data-app-key="{{ $app['key'] }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-medium break-words" translate="no">{{ $app['name'] }}</p>
                                <p class="pr-mono break-all text-xs" style="color: var(--ds-muted)" title="{{ $app['file'] }}">{{ $app['file'] }}</p>
                            </div>
                            <div class="flex flex-wrap gap-1">
                                <x-lockdown.badge tone="sky" icon="monitor">{{ $app['device_count'] }} {{ $app['device_count'] === 1 ? 'PC' : 'PCs' }}</x-lockdown.badge>
                                <x-lockdown.badge tone="amber">{{ $app['would_block'] }} would be blocked</x-lockdown.badge>
                                @if ($app['blocked'] > 0)<x-lockdown.badge tone="rose" icon="ban">{{ $app['blocked'] }} blocked</x-lockdown.badge>@endif
                                @if (! $app['sha256'])<x-lockdown.badge tone="slate" icon="info">no fingerprint</x-lockdown.badge>@endif
                            </div>
                        </div>
                        <p class="mt-1 text-xs" style="color: var(--ds-muted)"><span>Seen on</span> <span translate="no">{{ implode(', ', $app['device_names']) }}</span>@if ($app['device_count'] > 3) <span>and {{ $app['device_count'] - 3 }} more</span>@endif @if ($app['last_seen'])<span>Last seen</span> <span translate="no">{{ $app['last_seen']->diffForHumans() }}</span>@endif</p>
                        @if ($app['dms_component'])
                            <x-ui.alert tone="danger" class="mt-2">This is part of DMS itself. Do not enforce until it is fixed; it cannot be allowed here.</x-ui.alert>
                        @elseif ($canAllow && count($policyOptions) > 0)
                            <form method="post" action="{{ route('admin.lockdown.apps.allow') }}" class="mt-3 flex flex-wrap items-end gap-2" data-allow-form>
                                @csrf
                                <input type="hidden" name="name" value="{{ $app['name'] }}">
                                <input type="hidden" name="sha256" value="{{ $app['sha256'] }}">
                                <input type="hidden" name="path" value="{{ $app['folder_rule'] }}">
                                @if (count($policyOptions) > 1)
                                    <label class="text-xs" style="color: var(--ds-text-2)">For policy
                                        <select name="policy_id" class="pr-field">@foreach ($policyOptions as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                                    </label>
                                @else
                                    <input type="hidden" name="policy_id" value="{{ array_key_first($policyOptions) }}">
                                @endif
                                <label class="text-xs" style="color: var(--ds-text-2)">Confirm with your password (only when the policy is enforcing)
                                    <input type="password" name="confirm_password" autocomplete="current-password" class="pr-field" data-allow-password>
                                </label>
                                @error('confirm_password')<p class="w-full text-xs text-red-700">{{ $message }}</p>@enderror
                                <button type="submit" name="kind" value="hash" class="ds-btn ds-btn--primary ds-btn--sm" @disabled(! $app['can_allow_hash']) data-allow-hash><x-icon name="check" :size="16" /><span>Allow this app</span></button>
                                @if ($app['can_allow_folder'])
                                    <button type="submit" name="kind" value="path" class="ds-btn ds-btn--secondary ds-btn--sm" data-allow-folder><x-icon name="folder-open" :size="16" /><span>Allow its whole folder</span></button>
                                @endif
                            </form>
                            @if (! $app['can_allow_hash'])
                                <p class="mt-1 text-xs" style="color: var(--ds-muted)"><span>This file has no fingerprint in the report, so it cannot be allowed by fingerprint.</span>@if (! $app['can_allow_folder']) <span>{{ $app['folder_problem'] }}</span>@endif</p>
                            @endif
                        @elseif (count($policyOptions) === 0)
                            <p class="mt-2 text-xs" style="color: var(--ds-muted)">These PCs have no application control policy to add it to.</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>

    <x-ui.card title="Ready to enforce" description="A policy can be switched to blocking only when every PC it reaches has audited long enough and DMS itself would not be blocked." icon="shield-check" id="ready-to-enforce" data-ready-section>
        @forelse ($cards as $card)
            @php $gate = $card['gate']; @endphp
            <div class="@if (! $loop->first) mt-3 @endif rounded-xl border p-3" style="border-color: var(--ds-border)" data-policy-card="{{ $card['policy']->id }}" data-ready="{{ $card['ready_to_enforce'] ? '1' : '0' }}">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="min-w-0">
                        <a href="{{ route('admin.lockdown.policies.show', ['policyId' => $card['policy']->id]) }}" class="font-medium underline-offset-2 hover:underline break-words" translate="no">{{ $card['policy']->name }}</a>
                        <p class="text-xs" style="color: var(--ds-muted)">{{ $gate['ready_count'] }} of {{ $gate['total'] }} PCs ready, {{ $card['required_hours'] }} hours of audit required</p>
                    </div>
                    <x-lockdown.mode-badge :mode="$card['mode']" />
                </div>
                @if ($gate['total'] > 0)
                    <x-ui.progress class="mt-2" :value="$gate['ready_count']" :max="$gate['total']" label="PCs ready" :tone="$gate['ready_count'] === $gate['total'] ? 'success' : null" />
                @endif
                @if ($card['mode'] === 'audit')
                    @if ($card['ready_to_enforce'])
                        <p class="mt-2 text-sm" style="color: var(--ds-success-fg)">Every PC passed. You can enforce.
                            <a href="{{ route('admin.lockdown.policies.show', ['policyId' => $card['policy']->id]) }}#enforce" class="font-semibold underline">Review and enforce</a></p>
                    @elseif ($card['pending'])
                        <p class="mt-2 text-sm" style="color: var(--ds-warning-fg)">Request {{ $card['pending']->display_id }} is waiting for approval.</p>
                    @else
                        <ul class="mt-2 space-y-1 text-xs" style="color: var(--ds-text-2)">
                            @foreach (collect($gate['devices'])->where('ready', false)->take(5) as $d)
                                <li><span class="font-medium" translate="no">{{ $d['hostname'] }}</span>: <span>{{ $d['reason'] }}</span>@if ($d['code'] === 'audit_period_not_met' && $d['audit_hours'] !== null) <span>({{ $d['audit_hours'] }} of {{ $d['required_hours'] }} hours)</span>@endif</li>
                            @endforeach
                            @if ($gate['total'] === 0)<li>This policy is not assigned to a PC yet.</li>@endif
                        </ul>
                    @endif
                @endif
            </div>
        @empty
            <x-ui.empty icon="shield-check" title="No application control policy yet" text="Create the audit policy under Policies to start learning what your PCs run.">
                <x-ui.button variant="primary" icon="plus" :href="route('admin.lockdown.policies')">Policies</x-ui.button>
            </x-ui.empty>
        @endforelse
    </x-ui.card>

    <x-ui.card title="Computers" icon="monitor" flush id="computers" data-devices-section>
        @if (count($devices) === 0)
            <x-ui.empty icon="monitor" title="No computers have reported yet" text="After a policy reaches a PC, its mode and audit progress appear here." />
        @else
            <div class="ds-table-wrap overflow-x-auto">
                <table class="ds-table pr-table min-w-[30rem]" data-lockdown-devices>
                    <thead><tr><th>Computer</th><th>Mode</th><th>Audit progress</th><th>Would be blocked</th><th>Reported</th></tr></thead>
                    <tbody>
                        @foreach ($devices as $row)
                            <tr data-device-row="{{ $row['device_id'] }}">
                                <td><a href="{{ route('admin.lockdown.devices.show', ['deviceId' => $row['device_id']]) }}" class="font-medium underline-offset-2 hover:underline" translate="no">{{ $row['hostname'] }}</a>
                                    @if ($row['drift'])<br><x-lockdown.badge tone="rose">Policy missing</x-lockdown.badge>@endif
                                    @if ($row['reboot_required'])<br><x-lockdown.badge tone="amber" icon="refresh-cw">Restart needed</x-lockdown.badge>@endif
                                </td>
                                <td><x-lockdown.mode-badge :mode="$row['mode']" data-mode="{{ $row['mode'] }}" /></td>
                                <td>
                                    @if ($row['mode'] === 'audit')
                                        <x-ui.progress class="w-28" :value="$row['progress']" label="Audit progress" />
                                        <span class="text-xs" style="color: var(--ds-muted)" data-audit-progress>{{ $row['audit_hours'] ?? 0 }} / {{ $row['required_hours'] }} hours</span>
                                    @elseif ($row['mode'] === 'enforce')
                                        <span class="text-xs" style="color: var(--ds-muted)">Enforcing</span>
                                    @else
                                        <span class="text-xs" style="color: var(--ds-muted)">-</span>
                                    @endif
                                </td>
                                <td>{{ number_format($row['would_block']) }}@if ($row['blocked'] > 0) <span class="text-xs" style="color: var(--ds-danger-fg)">({{ $row['blocked'] }} blocked)</span>@endif
                                    @if ($row['dms_would_block'] > 0 || $row['dms_blocked'] > 0)<br><x-lockdown.badge tone="rose">DMS affected</x-lockdown.badge>@endif</td>
                                <td class="text-xs" style="color: var(--ds-muted)">{{ $row['reported_at']?->diffForHumans() ?? 'never' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.card>


    @include('admin.lockdown.partials.notes')
    </div>
</x-lockdown.page>
