@php
    use App\Support\Protection\ProtectionFormat;

    $opTone = fn (?string $status) => match ($status) { 'issued' => 'emerald', 'approved' => 'sky', 'pending_approval' => 'amber', 'rejected', 'expired' => 'rose', default => 'slate' };
@endphp
<x-protection.page title="Recovery codes and approvals" description="Codes and approvals" help="Give a recovery code to someone locked out at a PC, and decide requests that are waiting for an admin's password.">
    {{-- Modern view only: the key rack (partials/modern-desk/protection-pc-recovery); it replaces the five coverage tiles below. --}}
    @include('partials.modern-desk.protection-pc-recovery')

    <section class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5" aria-label="Recovery coverage" data-pd-classic>
        <x-protection.metric label="Devices with a recovery key" :value="number_format($coverage['devices_with_recovery_key'])" hint="Codes can be produced for these" />
        <x-protection.metric label="Engines installed" :value="number_format($coverage['engines_installed'])" />
        <x-protection.metric label="Installed without a key" :value="number_format($coverage['engines_installed_without_key'])" hint="No code possible until the key arrives" :tone="$coverage['engines_installed_without_key'] > 0 ? 'amber' : 'slate'" />
        <x-protection.metric label="Approvals waiting" :value="number_format($coverage['pending_approvals'])" hint="Waiting for an admin's password" :tone="$coverage['pending_approvals'] > 0 ? 'amber' : 'slate'" />
        <x-protection.metric label="Codes issued, 24 h" :value="number_format($coverage['issued_last_24h'])" />
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="approvals">
        <x-ui.section title="Approvals waiting for a decision" icon="clock" />
        <p class="mt-1 text-xs text-slate-500">Requests made by the automated assistant wait here until one admin confirms them with their own password. Until then no job exists. Approvals expire after 24 hours.</p>
        @if (empty($approvals))
            <x-protection.empty title="Nothing is waiting for approval" class="mt-4" />
        @else
            <div class="mt-4 space-y-3">
                @foreach ($approvals as $approval)
                    <article class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" data-approval-row="{{ $approval['id'] }}">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-semibold">
                                    @if ($approval['kind'] === 'recovery')
                                        Emergency recovery code for {{ $approval['hostname'] ?? 'a device' }} (challenge ending {{ $approval['challenge_last3'] }})
                                    @else
                                        {{ ProtectionFormat::actionLabel($approval['action']) }} on {{ number_format($approval['devices'] ?? 0) }} {{ \Illuminate\Support\Str::plural('device', $approval['devices'] ?? 0) }}
                                    @endif
                                    <x-protection.badge :tone="$approval['risk'] === 'critical' ? 'rose' : 'amber'">{{ $approval['risk'] }} risk</x-protection.badge>
                                </p>
                                <p class="mt-1 text-xs">{{ $approval['reason'] }}</p>
                                <p class="mt-1 text-xs text-amber-800">Requested by {{ $approval['requested_by'] }} {{ ProtectionFormat::ago($approval['created_at']) }} · expires {{ ProtectionFormat::ago($approval['expires_at']) ?? 'never' }} · needs <span class="pr-mono">{{ $approval['required_permission'] }}</span></p>
                                @if ($approval['batch_id'])<a href="{{ route('admin.protection.batches.show', ['batchId' => $approval['batch_id']]) }}" class="text-xs underline">See the devices in this batch</a>@endif
                            </div>
                            @if ($approval['can_decide'])
                                <div class="flex flex-wrap items-end gap-2">
                                    <form method="POST" action="{{ route('admin.protection.approvals.approve', ['approvalId' => $approval['id']]) }}" class="flex flex-wrap items-end gap-2" onsubmit="return confirm('Approve this request?');">
                                        @csrf
                                        <input type="text" name="note" maxlength="500" placeholder="Note (optional)" aria-label="Decision note" class="pr-field w-44">
                                        <x-ui.confirm-password />
                                        <button class="pr-btn pr-btn-primary pr-btn-sm">Approve</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.protection.approvals.reject', ['approvalId' => $approval['id']]) }}" onsubmit="return confirm('Reject this request?');">
                                        @csrf
                                        <button class="pr-btn pr-btn-danger pr-btn-sm">Reject</button>
                                    </form>
                                </div>
                            @else
                                <p class="text-xs text-amber-800">You need the <span class="pr-mono">{{ $approval['required_permission'] }}</span> permission to decide this.</p>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </section>

    @if ($can['recovery'])
        <section class="grid gap-5 xl:grid-cols-2 pd-plain">
            <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="give-code">
                <x-ui.section title="Give someone a recovery code" icon="key-round" />
                <p class="mt-1 text-sm text-slate-600">The person at the device reads the 9-digit challenge from its screen. Enter it here with the purpose and a reason; you get the 10-digit response.</p>
                <p class="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-2 text-xs text-amber-900">An emergency recovery code needs your own password below; the code is shown at once and the confirmation is audited. The response is shown once, on the next page, and is not stored anywhere. Do not refresh that page. Each request is audited with the reason and the last three digits of the challenge only.</p>
                <form method="POST" action="{{ route('admin.protection.recovery.respond') }}" class="mt-4 space-y-3" autocomplete="off" onsubmit="return confirm('Get a recovery response for 1 device? The 10-digit response is shown once and cannot be shown again.');">
                    @csrf
                    <div>
                        <label for="rr-device" class="pr-label">Device (hostname or id)</label>
                        <input id="rr-device" type="text" name="device" value="{{ old('device') }}" maxlength="100" class="pr-field" autocomplete="off" required>
                        @error('device')<p class="pr-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label for="rr-challenge" class="pr-label">Challenge (9 digits)</label>
                            <input id="rr-challenge" type="text" name="challenge" inputmode="numeric" maxlength="16" placeholder="123-456-789" class="pr-field pr-mono" autocomplete="off" required>
                            @error('challenge')<p class="pr-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="rr-purpose" class="pr-label">Purpose</label>
                            <select id="rr-purpose" name="purpose" class="pr-field">
                                @foreach ($purposes as $value => $label)<option value="{{ $value }}" @selected(old('purpose') === $value)>{{ $label }}</option>@endforeach
                            </select>
                        </div>
                    </div>
                    <div>
                        <label for="rr-reason" class="pr-label">Reason (required)</label>
                        <input id="rr-reason" type="text" name="reason" value="{{ old('reason') }}" minlength="5" maxlength="500" class="pr-field" required>
                        @error('reason')<p class="pr-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="space-y-1">
                        <label for="rr-password" class="block text-xs font-medium text-slate-700">Confirm with your password <span class="font-normal text-slate-500">(needed for emergency recovery)</span></label>
                        <input id="rr-password" type="password" name="confirm_password" autocomplete="current-password" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        @error('confirm_password')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="pr-btn pr-btn-primary">Get the response</button>
                </form>
            </article>

            <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <x-ui.section title="Uninstall the protection engine" icon="triangle-alert" />
                <p class="mt-1 text-sm text-slate-600">Removes the engine from the devices you choose. You confirm it with your own password on the next page and the jobs are created at once. A device refuses while a volume is protected in the current or next session: thaw it first.</p>
                <form method="POST" action="{{ route('admin.protection.actions.start') }}" class="mt-4 space-y-3">
                    @csrf
                    <input type="hidden" name="op" value="engine_uninstall">
                    <input type="hidden" name="return_to" value="{{ url()->full() }}">
                    @include('admin.protection.partials.target-picker', ['pickerId' => 'un', 'groups' => $groups])
                    <button type="submit" class="pr-btn pr-btn-danger">Review uninstall request</button>
                </form>
            </article>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <x-ui.section title="Issued and requested codes" icon="history" />
                    <p class="text-xs text-slate-500">Audit view. Only the last three digits of a challenge are kept; codes and secrets are never stored.</p>
                </div>
                <form method="GET" action="{{ route('admin.protection.recovery') }}" class="flex flex-wrap items-end gap-2">
                    <div>
                        <label for="ro-purpose" class="pr-label">Purpose</label>
                        <select id="ro-purpose" name="purpose" class="pr-field"><option value="">Any</option>@foreach ($purposes as $value => $label)<option value="{{ $value }}" @selected(($filters['purpose'] ?? null) === $value)>{{ $label }}</option>@endforeach</select>
                    </div>
                    <div>
                        <label for="ro-status" class="pr-label">Status</label>
                        <select id="ro-status" name="status" class="pr-field"><option value="">Any</option>@foreach (['issued', 'pending_approval', 'approved', 'rejected', 'expired'] as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? null) === $status)>{{ \App\Support\Protection\ProtectionFormat::humanize($status) }}</option>@endforeach</select>
                    </div>
                    <button type="submit" class="pr-btn pr-btn-secondary">Filter</button>
                </form>
            </div>
            @if ($operations->total() === 0)
                <x-protection.empty title="{{ $filters === [] ? 'No recovery code has been requested yet' : 'No recovery operation matches these filters' }}" class="mt-4" />
            @else
                <div class="mt-3 overflow-x-auto">
                    <table class="pr-table min-w-[50rem]">
                        <thead><tr><th>When</th><th>Device</th><th>Purpose</th><th>Challenge</th><th>Status</th><th>Requested by</th><th>Reason</th></tr></thead>
                        <tbody>
                            @foreach ($operations as $operation)
                                <tr data-operation-row="{{ $operation['id'] }}">
                                    <td><x-protection.time :value="$operation['created_at']" /></td>
                                    <td><a href="{{ route('admin.protection.devices.show', ['deviceId' => $operation['device_id']]) }}" class="font-medium hover:underline">{{ $operation['hostname'] ?? $operation['device_id'] }}</a></td>
                                    <td class="pr-mono text-xs">{{ $operation['purpose'] }}</td>
                                    <td class="pr-mono text-xs">ends in {{ $operation['challenge_last3'] }}</td>
                                    <td><x-protection.badge :tone="$opTone($operation['status'])">{{ $operation['status'] }}</x-protection.badge>@if ($operation['issued_at'])<p class="text-[11px] text-slate-500">issued {{ ProtectionFormat::dateTime($operation['issued_at']) }}</p>@endif</td>
                                    <td class="text-xs">{{ $operation['requested_by'] ? ($users[$operation['requested_by']] ?? 'User '.$operation['requested_by']) : ProtectionFormat::EMPTY }}@if ($operation['approved_by'])<p class="text-[11px] text-slate-500">decided by {{ $users[$operation['approved_by']] ?? 'User '.$operation['approved_by'] }}</p>@endif</td>
                                    <td class="text-xs text-slate-600">{{ $operation['reason'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-4">{{ $operations->links('admin.protection.partials.pagination') }}</div>
            @endif
        </section>
    @else
        <x-protection.empty title="Recovery codes and their audit need the protection.recovery permission">You can see the key coverage and the approvals waiting above. Ask an administrator for the permission if you need to give out recovery codes.</x-protection.empty>
    @endif
</x-protection.page>
