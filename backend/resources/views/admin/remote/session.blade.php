@php
    $label = ['awaiting_approval' => 'Waiting for approval', 'awaiting_consent' => 'Waiting for the person at the PC to answer', 'ready' => 'Ready to open', 'active' => 'Open', 'ended' => 'Ended', 'declined' => 'Declined', 'expired' => 'Expired', 'failed' => 'Failed', 'cancelled' => 'Cancelled'];
    $consent = ['not_required' => 'Not required by the rule', 'pending' => 'Asked, no answer yet', 'granted' => 'The person said yes', 'denied' => 'The person said no', 'timeout' => 'Nobody answered (counts as no)', 'no_user' => 'Nobody is signed in', 'notified' => 'The person was told', 'failed' => 'The PC could not ask'];
    $open = in_array($session->status, ['awaiting_approval', 'awaiting_consent', 'ready', 'active'], true);
@endphp
<x-remote.page title="Remote session" description="Recorded in the audit log" help="Every step of this session is recorded in the audit log. Open the audit log to review it.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-remote-session>
        <dl class="grid gap-3 text-sm md:grid-cols-2">
            <div><dt class="text-xs uppercase text-slate-500">Computer</dt><dd>@if ($device)<a class="underline" href="{{ route('admin.devices.show', ['deviceId' => $device->id]) }}">{{ $device->hostname }}</a>@else Removed computer @endif</dd></div>
            <div><dt class="text-xs uppercase text-slate-500">Technician</dt><dd>{{ $requester?->name ?? 'Unknown' }}</dd></div>
            <div><dt class="text-xs uppercase text-slate-500">Tool and method</dt><dd>{{ ucfirst($session->provider) }}, {{ $session->method }}</dd></div>
            <div><dt class="text-xs uppercase text-slate-500">Rule that applied</dt><dd>{{ \App\Services\Remote\RemoteRules::MODES[$session->policy_mode] ?? $session->policy_mode }}</dd></div>
            <div class="md:col-span-2"><dt class="text-xs uppercase text-slate-500">Reason</dt><dd>{{ $session->reason }}</dd></div>
            <div><dt class="text-xs uppercase text-slate-500">Person at the PC</dt><dd data-consent>{{ $consent[$session->consent_result] ?? $session->consent_result }}@if ($session->consent_user) ({{ $session->consent_user }})@endif</dd></div>
            <div><dt class="text-xs uppercase text-slate-500">State</dt><dd data-state="{{ $session->status }}">{{ $label[$session->status] ?? $session->status }}</dd></div>
            @if ($approver)<div><dt class="text-xs uppercase text-slate-500">Approved by</dt><dd>{{ $approver->name }} at {{ $session->approved_at?->format('Y-m-d H:i') }}</dd></div>@endif
            @if ($session->started_at)<div><dt class="text-xs uppercase text-slate-500">Opened</dt><dd>{{ $session->started_at->format('Y-m-d H:i') }}@if ($session->ended_at) to {{ $session->ended_at->format('H:i') }}@endif</dd></div>@endif
            @if ($session->note)<div class="md:col-span-2"><dt class="text-xs uppercase text-slate-500">Note</dt><dd>{{ $session->note }}</dd></div>@endif
        </dl>

        @if (session('remote_instructions'))
            <div class="mt-4 rounded-xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-950" data-remote-instructions>{{ session('remote_instructions') }}</div>
        @endif

        @if ($open)
            <div class="mt-5 flex flex-wrap gap-2">
                @if ($session->status === 'awaiting_approval' && $can['unattended'])
                    <form method="post" action="{{ route('admin.remote.sessions.approve', ['id' => $session->id]) }}" class="flex flex-wrap items-end gap-2">@csrf<x-ui.confirm-password /><button class="rounded-lg bg-emerald-700 px-4 py-2 text-sm text-white" type="submit">Approve</button></form>
                    <form method="post" action="{{ route('admin.remote.sessions.decline', ['id' => $session->id]) }}">@csrf<button formnovalidate class="rounded-lg border border-rose-300 px-4 py-2 text-sm text-rose-800" type="submit">Decline</button></form>
                @elseif ($session->status === 'awaiting_approval')
                    <p class="text-sm text-slate-600">Someone with the "remote.unattended" permission approves this by confirming with their password.</p>
                @endif
                @if (in_array($session->status, ['ready', 'active'], true) && $isOwner && $can['start'])
                    <form method="post" action="{{ route('admin.remote.sessions.connect', ['id' => $session->id]) }}" target="_blank" rel="noopener">@csrf<button class="rounded-lg bg-slate-900 px-4 py-2 text-sm text-white" type="submit" data-connect>{{ $session->status === 'active' ? 'Open the session again' : 'Open session' }}</button></form>
                    <p class="basis-full text-xs text-slate-500">The link is created when you click, works only for this computer, and stops working after {{ $session->max_minutes }} minutes. It is not saved anywhere.</p>
                @endif
                @if ($session->status === 'awaiting_consent')
                    <p class="text-sm text-slate-600">The question is shown on the PC the next time it checks in. Reload this page to see the answer.</p>
                @endif
                @if ($can['start'] && $session->status !== 'active')
                    <form method="post" action="{{ route('admin.remote.sessions.cancel', ['id' => $session->id]) }}">@csrf<button class="rounded-lg border border-slate-300 px-4 py-2 text-sm text-slate-700" type="submit">Cancel</button></form>
                @endif
                @if ($can['start'] && $session->status === 'active')
                    <form method="post" action="{{ route('admin.remote.sessions.end', ['id' => $session->id]) }}">@csrf<button class="rounded-lg border border-slate-300 px-4 py-2 text-sm text-slate-700" type="submit">End session</button></form>
                @endif
            </div>
        @endif
    </section>
</x-remote.page>
