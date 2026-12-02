@php
    $label = ['awaiting_approval' => 'Waiting for approval', 'awaiting_consent' => 'Waiting for the person at the PC', 'ready' => 'Ready to open', 'active' => 'Open', 'ended' => 'Ended', 'declined' => 'Declined', 'expired' => 'Expired', 'failed' => 'Failed', 'cancelled' => 'Cancelled'];
    $consent = ['not_required' => 'Not required by the rule', 'pending' => 'Asked, no answer yet', 'granted' => 'Person said yes', 'denied' => 'Person said no', 'timeout' => 'No answer (counts as no)', 'no_user' => 'Nobody signed in', 'notified' => 'Person was told', 'failed' => 'Could not ask'];
@endphp
<x-remote.page title="Remote sessions" description="Who connected to which computer" help="Who connected to which computer, how, why, and whether the person at the computer agreed. Start a session from a computer's page.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-remote-sessions>
        @if ($sessions->isEmpty())
            <p class="text-sm text-slate-600">No remote sessions yet. Open a computer under Devices and choose "Remote support".</p>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead><tr class="text-left text-xs uppercase tracking-wide text-slate-500"><th class="py-2 pr-3">When</th><th class="pr-3">Computer</th><th class="pr-3">Technician</th><th class="pr-3">How</th><th class="pr-3">Reason</th><th class="pr-3">Person at the PC</th><th class="pr-3">State</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($sessions as $s)
                            <tr data-session-row>
                                <td class="py-2 pr-3 whitespace-nowrap"><a class="underline" href="{{ route('admin.remote.sessions.show', ['id' => $s->id]) }}">{{ $s->created_at?->format('Y-m-d H:i') }}</a></td>
                                <td class="pr-3">{{ $devices[$s->device_id] ?? 'Removed computer' }}</td>
                                <td class="pr-3">{{ $people[$s->requested_by] ?? 'Unknown' }}</td>
                                <td class="pr-3">{{ ucfirst($s->provider) }} / {{ $s->method }}</td>
                                <td class="pr-3 max-w-xs truncate" title="{{ $s->reason }}">{{ $s->reason }}</td>
                                <td class="pr-3">{{ $consent[$s->consent_result] ?? $s->consent_result }}</td>
                                <td class="pr-3">{{ $label[$s->status] ?? $s->status }}@if ($s->ended_at && $s->started_at) <span class="text-xs text-slate-500">({{ $s->started_at->diffInMinutes($s->ended_at) }} min)</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</x-remote.page>
