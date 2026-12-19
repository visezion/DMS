@php
    $label = ['awaiting_approval' => 'Waiting for approval', 'awaiting_consent' => 'Waiting for the person at the PC', 'ready' => 'Ready to open', 'active' => 'Open', 'ended' => 'Ended', 'declined' => 'Declined', 'expired' => 'Expired', 'failed' => 'Failed', 'cancelled' => 'Canceled'];
    $tone = ['awaiting_approval' => 'warning', 'awaiting_consent' => 'warning', 'ready' => 'info', 'active' => 'success', 'ended' => 'neutral', 'declined' => 'danger', 'expired' => 'neutral', 'failed' => 'danger', 'cancelled' => 'neutral'];
    $consent = ['not_required' => 'Not required by the rule', 'pending' => 'Asked, no answer yet', 'granted' => 'Person said yes', 'denied' => 'Person said no', 'timeout' => 'No answer (counts as no)', 'no_user' => 'Nobody signed in', 'notified' => 'Person was told', 'failed' => 'Could not ask'];
    $openStates = ['awaiting_approval', 'awaiting_consent', 'ready', 'active'];
    $openCount = $sessions->whereIn('status', ['ready', 'active'])->count();
    $waitingCount = $sessions->whereIn('status', ['awaiting_approval', 'awaiting_consent'])->count();
    $deniedCount = $sessions->whereIn('status', ['declined', 'failed'])->count();
@endphp
<x-remote.page title="Remote sessions" description="Who connected to which computer" help="Who connected to which computer, how, why, and whether the person at the computer agreed. Start a session from a computer's page.">
    @include('partials.modern-desk.remote-sessions')
    <section class="ds-stats" data-rm-classic>
        <x-ui.stat label="Sessions" :value="$sessions->count()" icon="monitor-up" noTranslate />
        <x-ui.stat label="Open now" :value="$openCount" icon="activity" :tone="$openCount > 0 ? 'warning' : null" noTranslate />
        <x-ui.stat label="Waiting for approval" :value="$waitingCount" icon="clock" noTranslate />
        <x-ui.stat label="Declined" :value="$deniedCount" icon="circle-x" :tone="$deniedCount > 0 ? 'danger' : null" noTranslate />
    </section>

    <x-ui.card title="Remote sessions" icon="monitor-up" flush data-remote-sessions data-rm-classic>
        @if ($sessions->isEmpty())
            <x-ui.empty icon="monitor-up" title="No remote sessions yet" text="Open a computer under Devices and choose Remote support.">
                <x-ui.button variant="primary" icon="monitor" :href="route('admin.devices')">All devices</x-ui.button>
            </x-ui.empty>
        @else
            <div class="ds-table-wrap">
                <table class="ds-table">
                    <thead><tr><th>When</th><th>Computer</th><th>Technician</th><th>How</th><th>Reason</th><th>Person at the PC</th><th>State</th></tr></thead>
                    <tbody>
                        @foreach ($sessions as $s)
                            <tr data-session-row>
                                <td class="whitespace-nowrap"><a class="underline" href="{{ route('admin.remote.sessions.show', ['id' => $s->id]) }}"><span translate="no">{{ $s->created_at?->format('Y-m-d H:i') }}</span></a></td>
                                <td>{{ $devices[$s->device_id] ?? 'Removed computer' }}</td>
                                <td>{{ $people[$s->requested_by] ?? 'Unknown' }}</td>
                                <td><span translate="no">{{ ucfirst($s->provider) }} / {{ $s->method }}</span></td>
                                <td class="max-w-xs truncate" title="{{ $s->reason }}">{{ $s->reason }}</td>
                                <td>{{ $consent[$s->consent_result] ?? $s->consent_result }}</td>
                                <td class="whitespace-nowrap"><x-ui.badge :tone="$tone[$s->status] ?? 'neutral'" :label="$label[$s->status] ?? $s->status" />@if ($s->ended_at && $s->started_at) <span class="text-xs text-slate-500" translate="no">({{ $s->started_at->diffInMinutes($s->ended_at) }} min)</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.card>
</x-remote.page>
