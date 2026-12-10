@php
    use App\Services\Lockdown\LockdownText;

    $byMode = collect($devices)->groupBy('mode')->map->count();
    $readyDevices = collect($devices)->where('ready', true)->count();
    $dmsWarn = collect($devices)->filter(fn ($d) => $d['dms_would_block'] > 0 || $d['dms_blocked'] > 0)->count();
    $canAllow = $can['audit'] || $can['enforce'];
@endphp
<x-lockdown.page title="Application control" description="Control which programs may run" help="Decide which programs may run on the PCs. DMS first watches without blocking, you approve the apps you need, then you turn blocking on.">
    <section aria-label="Counts">
        <div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
            <x-protection.metric label="Learning (audit)" :value="number_format($byMode['audit'] ?? 0)" hint="Nothing is blocked yet" tone="sky" data-count="audit" />
            <x-protection.metric label="Enforcing" :value="number_format($byMode['enforce'] ?? 0)" hint="Unapproved programs are blocked" tone="emerald" data-count="enforce" />
            <x-protection.metric label="Ready to enforce" :value="number_format($readyDevices)" hint="Audit finished, nothing of DMS affected" :tone="$readyDevices > 0 ? 'emerald' : 'slate'" data-count="ready" />
            <x-protection.metric label="DMS would be blocked" :value="number_format($dmsWarn)" hint="Fix before enforcing" :tone="$dmsWarn > 0 ? 'rose' : 'slate'" data-count="dms" />
        </div>
    </section>

    @include('admin.lockdown.partials.approvals', ['approvals' => $approvals, 'can' => $can, 'userId' => $userId])

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="apps-to-approve" data-apps-section>
        <h3 class="text-lg font-semibold text-slate-900">Apps to approve</h3>
        <p class="mt-1 text-sm text-slate-600">Programs the PCs would have blocked, most PCs first. Allow the ones your classes need; the rest stay blocked once you enforce.</p>
        @if (count($apps) === 0)
            <x-protection.empty class="mt-4" title="Nothing to approve right now">When a PC in audit starts a program that is not part of Windows, not signed by Microsoft and not yet allowed, it shows up here.</x-protection.empty>
        @else
            <ul class="mt-4 space-y-3">
                @foreach ($apps as $app)
                    @php $policyOptions = $app['policy_ids']; @endphp
                    <li class="rounded-xl border border-slate-200 p-3" data-app-row data-app-key="{{ $app['key'] }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-medium text-slate-900 break-words" translate="no">{{ $app['name'] }}</p>
                                <p class="pr-mono break-all text-xs text-slate-500" title="{{ $app['file'] }}">{{ $app['file'] }}</p>
                            </div>
                            <div class="flex flex-wrap gap-1">
                                <x-protection.badge tone="sky">{{ $app['device_count'] }} {{ \Illuminate\Support\Str::plural('PC', $app['device_count']) }}</x-protection.badge>
                                <x-protection.badge tone="amber">{{ $app['would_block'] }} would be blocked</x-protection.badge>
                                @if ($app['blocked'] > 0)<x-protection.badge tone="rose">{{ $app['blocked'] }} blocked</x-protection.badge>@endif
                                @if (! $app['sha256'])<x-protection.badge tone="slate" dashed>no fingerprint</x-protection.badge>@endif
                            </div>
                        </div>
                        <p class="mt-1 text-xs text-slate-500">On {{ implode(', ', $app['device_names']) }}@if ($app['device_count'] > 3) and {{ $app['device_count'] - 3 }} more @endif. @if ($app['last_seen']) Last seen {{ $app['last_seen']->diffForHumans() }}. @endif</p>
                        @if ($app['dms_component'])
                            <p class="mt-2 rounded-lg border border-rose-200 bg-rose-50 p-2 text-xs font-medium text-rose-900">This is part of DMS itself. Do not enforce until it is fixed; it cannot be allowed here.</p>
                        @elseif ($canAllow && count($policyOptions) > 0)
                            <form method="post" action="{{ route('admin.lockdown.apps.allow') }}" class="mt-3 flex flex-wrap items-end gap-2" data-allow-form>
                                @csrf
                                <input type="hidden" name="name" value="{{ $app['name'] }}">
                                <input type="hidden" name="sha256" value="{{ $app['sha256'] }}">
                                <input type="hidden" name="path" value="{{ $app['folder_rule'] }}">
                                @if (count($policyOptions) > 1)
                                    <label class="text-xs text-slate-600">For policy
                                        <select name="policy_id" class="pr-field">@foreach ($policyOptions as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                                    </label>
                                @else
                                    <input type="hidden" name="policy_id" value="{{ array_key_first($policyOptions) }}">
                                @endif
                                <label class="text-xs text-slate-600">Confirm with your password (only when the policy is enforcing)
                                    <input type="password" name="confirm_password" autocomplete="current-password" class="pr-field" data-allow-password>
                                </label>
                                @error('confirm_password')<p class="w-full text-xs text-red-700">{{ $message }}</p>@enderror
                                <button type="submit" name="kind" value="hash" class="pr-btn pr-btn-primary pr-btn-sm" @disabled(! $app['can_allow_hash']) data-allow-hash>Allow this app</button>
                                @if ($app['can_allow_folder'])
                                    <button type="submit" name="kind" value="path" class="pr-btn pr-btn-secondary pr-btn-sm" data-allow-folder>Allow its whole folder</button>
                                @endif
                            </form>
                            @if (! $app['can_allow_hash'])
                                <p class="mt-1 text-xs text-slate-500">This file has no fingerprint in the report, so it cannot be allowed by fingerprint.@if (! $app['can_allow_folder']) {{ $app['folder_problem'] }}@endif</p>
                            @endif
                        @elseif (count($policyOptions) === 0)
                            <p class="mt-2 text-xs text-slate-500">These PCs have no application control policy to add it to.</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="ready-to-enforce" data-ready-section>
        <h3 class="text-lg font-semibold text-slate-900">Ready to enforce</h3>
        <p class="mt-1 text-sm text-slate-600">A policy can be switched to blocking only when every PC it reaches has audited long enough and DMS itself would not be blocked.</p>
        @forelse ($cards as $card)
            @php $gate = $card['gate']; @endphp
            <div class="mt-3 rounded-xl border border-slate-200 p-3" data-policy-card="{{ $card['policy']->id }}" data-ready="{{ $card['ready_to_enforce'] ? '1' : '0' }}">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="min-w-0">
                        <a href="{{ route('admin.lockdown.policies.show', ['policyId' => $card['policy']->id]) }}" class="font-medium text-slate-900 underline-offset-2 hover:underline break-words" translate="no">{{ $card['policy']->name }}</a>
                        <p class="text-xs text-slate-500">{{ $gate['ready_count'] }} of {{ $gate['total'] }} PCs ready, {{ $card['required_hours'] }} hours of audit required</p>
                    </div>
                    <x-protection.badge :tone="\App\Services\Lockdown\LockdownText::MODE_TONES[$card['mode']]">{{ LockdownText::mode($card['mode']) }}</x-protection.badge>
                </div>
                @if ($card['mode'] === 'audit')
                    @if ($card['ready_to_enforce'])
                        <p class="mt-2 text-sm text-emerald-800">Every PC passed. You can enforce.
                            <a href="{{ route('admin.lockdown.policies.show', ['policyId' => $card['policy']->id]) }}#enforce" class="font-semibold underline">Review and enforce</a></p>
                    @elseif ($card['pending'])
                        <p class="mt-2 text-sm text-amber-800">Request {{ $card['pending']->display_id }} is waiting for approval.</p>
                    @else
                        <ul class="mt-2 space-y-1 text-xs text-slate-600">
                            @foreach (collect($gate['devices'])->where('ready', false)->take(5) as $d)
                                <li><span class="font-medium" translate="no">{{ $d['hostname'] }}</span>: {{ $d['reason'] }}@if ($d['code'] === 'audit_period_not_met' && $d['audit_hours'] !== null) ({{ $d['audit_hours'] }} of {{ $d['required_hours'] }} hours)@endif</li>
                            @endforeach
                            @if ($gate['total'] === 0)<li>This policy is not assigned to a PC yet.</li>@endif
                        </ul>
                    @endif
                @endif
            </div>
        @empty
            <x-protection.empty class="mt-4" title="No application control policy yet">Create the audit policy under Policies to start learning what your PCs run.</x-protection.empty>
        @endforelse
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="computers" data-devices-section>
        <h3 class="text-lg font-semibold text-slate-900">Computers</h3>
        @if (count($devices) === 0)
            <x-protection.empty class="mt-4" title="No computers have reported yet">After a policy reaches a PC, its mode and audit progress appear here.</x-protection.empty>
        @else
            <div class="mt-3 overflow-x-auto">
                <table class="pr-table min-w-[30rem]" data-lockdown-devices>
                    <thead><tr><th>Computer</th><th>Mode</th><th>Audit progress</th><th>Would be blocked</th><th>Reported</th></tr></thead>
                    <tbody>
                        @foreach ($devices as $row)
                            <tr data-device-row="{{ $row['device_id'] }}">
                                <td><a href="{{ route('admin.lockdown.devices.show', ['deviceId' => $row['device_id']]) }}" class="font-medium underline-offset-2 hover:underline" translate="no">{{ $row['hostname'] }}</a>
                                    @if ($row['drift'])<br><x-protection.badge tone="rose">Policy missing</x-protection.badge>@endif
                                    @if ($row['reboot_required'])<br><x-protection.badge tone="amber">Restart needed</x-protection.badge>@endif
                                </td>
                                <td><x-protection.badge :tone="LockdownText::MODE_TONES[$row['mode']] ?? 'slate'" data-mode="{{ $row['mode'] }}">{{ LockdownText::mode($row['mode']) }}</x-protection.badge></td>
                                <td>
                                    @if ($row['mode'] === 'audit')
                                        <div class="h-2 w-28 overflow-hidden rounded-full bg-slate-200" role="progressbar" aria-valuenow="{{ $row['progress'] }}" aria-valuemin="0" aria-valuemax="100"><div class="h-2 rounded-full bg-sky-500" style="width: {{ $row['progress'] }}%"></div></div>
                                        <span class="text-xs text-slate-600" data-audit-progress>{{ $row['audit_hours'] ?? 0 }} / {{ $row['required_hours'] }} hours</span>
                                    @elseif ($row['mode'] === 'enforce')
                                        <span class="text-xs text-slate-600">Enforcing</span>
                                    @else
                                        <span class="text-xs text-slate-500">-</span>
                                    @endif
                                </td>
                                <td>{{ number_format($row['would_block']) }}@if ($row['blocked'] > 0) <span class="text-xs text-rose-700">({{ $row['blocked'] }} blocked)</span>@endif
                                    @if ($row['dms_would_block'] > 0 || $row['dms_blocked'] > 0)<br><x-protection.badge tone="rose">DMS affected</x-protection.badge>@endif</td>
                                <td class="text-xs text-slate-600">{{ $row['reported_at']?->diffForHumans() ?? 'never' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    @include('admin.lockdown.partials.notes')
</x-lockdown.page>
