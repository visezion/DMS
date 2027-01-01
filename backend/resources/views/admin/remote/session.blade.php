@php
    $label = ['awaiting_approval' => 'Waiting for approval', 'awaiting_consent' => 'Waiting for the person at the PC to answer', 'ready' => 'Ready to open', 'active' => 'Open', 'ended' => 'Ended', 'declined' => 'Declined', 'expired' => 'Expired', 'failed' => 'Failed', 'cancelled' => 'Canceled'];
    $tone = ['awaiting_approval' => 'warning', 'awaiting_consent' => 'warning', 'ready' => 'info', 'active' => 'success', 'ended' => 'neutral', 'declined' => 'danger', 'expired' => 'neutral', 'failed' => 'danger', 'cancelled' => 'neutral'];
    $heroTone = ['info' => 'accent'][$tone[$session->status] ?? 'neutral'] ?? ($tone[$session->status] ?? 'neutral');
    $consent = ['not_required' => 'Not required by the rule', 'pending' => 'Asked, no answer yet', 'granted' => 'The person said yes', 'denied' => 'The person said no', 'timeout' => 'Nobody answered (counts as no)', 'no_user' => 'Nobody is signed in', 'notified' => 'The person was told', 'failed' => 'The PC could not ask'];
    $open = in_array($session->status, ['awaiting_approval', 'awaiting_consent', 'ready', 'active'], true);
@endphp
<x-remote.page title="Remote session" description="Recorded in the audit log" help="Every step of this session is recorded in the audit log. Open the audit log to review it.">
    @include('partials.modern-desk.remote-session')
    <div data-rm-classic><x-ui.hero :tone="$heroTone" icon="monitor-up" :title="$device?->hostname ?? 'Removed computer'" :dataTitle="(bool) $device" data-remote-session>
        <div class="flex flex-wrap items-center gap-2" data-state="{{ $session->status }}">
            @if ($device)<span class="ds-chip font-semibold" translate="no">{{ $device->hostname }}</span>@else<span class="ds-chip">Removed computer</span>@endif
            <x-ui.badge :tone="$tone[$session->status] ?? 'neutral'" :label="$label[$session->status] ?? $session->status" />
            <span class="text-sm text-slate-600" translate="no">{{ ucfirst($session->provider) }}, {{ $session->method }}</span>
        </div>
        @if ($session->reason)<p class="mt-2 text-sm text-slate-700">{{ $session->reason }}</p>@endif
    </x-ui.hero></div>

    <x-ui.card title="Details" icon="file-text">
        <dl class="grid gap-3 text-sm md:grid-cols-2">
            <div><dt class="text-xs uppercase text-slate-500">Computer</dt><dd>@if ($device)<a class="underline" href="{{ route('admin.devices.show', ['deviceId' => $device->id]) }}">{{ $device->hostname }}</a>@else Removed computer @endif</dd></div>
            <div><dt class="text-xs uppercase text-slate-500">Technician</dt><dd>{{ $requester?->name ?? 'Unknown' }}</dd></div>
            <div><dt class="text-xs uppercase text-slate-500">Tool and method</dt><dd>{{ ucfirst($session->provider) }}, {{ $session->method }}</dd></div>
            <div><dt class="text-xs uppercase text-slate-500">Rule that applied</dt><dd>{{ \App\Services\Remote\RemoteRules::MODES[$session->policy_mode] ?? $session->policy_mode }}</dd></div>
            <div class="md:col-span-2"><dt class="text-xs uppercase text-slate-500">Reason</dt><dd>{{ $session->reason }}</dd></div>
            <div><dt class="text-xs uppercase text-slate-500">Person at the PC</dt><dd data-consent>{{ $consent[$session->consent_result] ?? $session->consent_result }}@if ($session->consent_user) ({{ $session->consent_user }})@endif</dd></div>
            <div><dt class="text-xs uppercase text-slate-500">State</dt><dd>{{ $label[$session->status] ?? $session->status }}</dd></div>
            @if ($approver)<div><dt class="text-xs uppercase text-slate-500">Approved by</dt><dd><span translate="no">{{ $approver->name }}</span> <span>at {{ $session->approved_at?->format('Y-m-d H:i') }}</span></dd></div>@endif
            @if ($session->started_at)<div><dt class="text-xs uppercase text-slate-500">Opened</dt><dd>{{ $session->started_at->format('Y-m-d H:i') }}@if ($session->ended_at) to {{ $session->ended_at->format('H:i') }}@endif</dd></div>@endif
            @if ($session->note)<div class="md:col-span-2"><dt class="text-xs uppercase text-slate-500">Note</dt><dd>{{ $session->note }}</dd></div>@endif
        </dl>
    </x-ui.card>

    @if (session('remote_instructions'))
        <x-ui.alert tone="info" data-remote-instructions>{{ session('remote_instructions') }}</x-ui.alert>
    @endif

    @if ($open)
        <x-ui.card title="Actions" icon="key-round">
            <div class="flex flex-wrap items-end gap-2">
                @if ($session->status === 'awaiting_approval' && $can['unattended'])
                    <form method="post" action="{{ route('admin.remote.sessions.approve', ['id' => $session->id]) }}" class="flex flex-wrap items-end gap-2">@csrf<x-ui.confirm-password /><button class="ds-btn ds-btn--primary" type="submit">Approve</button></form>
                    <form method="post" action="{{ route('admin.remote.sessions.decline', ['id' => $session->id]) }}">@csrf<button formnovalidate class="ds-btn ds-btn--danger" type="submit">Decline</button></form>
                @elseif ($session->status === 'awaiting_approval')
                    <p class="text-sm text-slate-600">Someone with the "remote.unattended" permission approves this by confirming with their password.</p>
                @endif
                @if (in_array($session->status, ['ready', 'active'], true) && $isOwner && $can['start'])
                    <form method="post" action="{{ route('admin.remote.sessions.connect', ['id' => $session->id]) }}" target="_blank" rel="noopener">@csrf<button class="ds-btn ds-btn--primary" type="submit" data-connect>{{ $session->status === 'active' ? 'Open the session again' : 'Open session' }}</button></form>
                    <p class="basis-full text-xs text-slate-500">The link is created when you click, works only for this computer, and stops working after {{ $session->max_minutes }} minutes. It is not saved anywhere.</p>
                @endif
                @if ($session->status === 'awaiting_consent')
                    <p class="text-sm text-slate-600">The question is shown on the PC the next time it checks in. Reload this page to see the answer.</p>
                @endif
                @if ($can['start'] && $session->status !== 'active')
                    <form method="post" action="{{ route('admin.remote.sessions.cancel', ['id' => $session->id]) }}">@csrf<button class="ds-btn ds-btn--secondary" type="submit">Cancel</button></form>
                @endif
                @if ($can['start'] && $session->status === 'active')
                    <form method="post" action="{{ route('admin.remote.sessions.end', ['id' => $session->id]) }}">@csrf<button class="ds-btn ds-btn--secondary" type="submit">End session</button></form>
                @endif
            </div>
        </x-ui.card>
    @endif
</x-remote.page>
