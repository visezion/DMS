{{--
    Modern view, Remote support > Sessions: the switchboard call log. Open sessions are pinned as live call cards (a ring pulses on an open session);
    every session is a row of the call log grouped by day, with a filter capsule (All, Open, Waiting, Declined). Each row opens the session page.
    Included by admin/remote/sessions.blade.php; reads $sessions, $devices, $people and the label maps of that view. Modern view only (.mu-only).
--}}
@php
    $rmGroup = fn ($s) => in_array($s->status, ['awaiting_approval', 'awaiting_consent'], true) ? 'wait' : (in_array($s->status, ['ready', 'active'], true) ? 'open' : (in_array($s->status, ['declined', 'failed'], true) ? 'bad' : 'done'));
    $rmGlyph = fn ($s) => $s->status === 'active' ? 'active' : (in_array($s->status, ['awaiting_approval', 'awaiting_consent'], true) ? 'wait' : (in_array($s->status, ['declined', 'failed'], true) ? 'bad' : ''));
    $rmLive = $sessions->filter(fn ($s) => in_array($s->status, $openStates, true))->values();
    $rmDays = $sessions->groupBy(fn ($s) => $s->created_at?->format('Y-m-d') ?? '-');
@endphp
<section class="mu-only rm-root" data-mu-desk="remote-sessions" aria-label="Remote sessions">
    <div class="rm-head">
        <div>
            <p class="rm-eyebrow"><x-icon name="monitor-up" :size="14" /> <span>Remote support</span></p>
            <h2>Remote sessions</h2>
            <p>Who connected to which computer</p>
        </div>
        <div class="rm-filter" role="group" aria-label="Filter" data-rm-filter>
            <button type="button" aria-pressed="true" data-f="all">All <span>{{ $sessions->count() }}</span></button>
            <button type="button" aria-pressed="false" data-f="open">Open now <span>{{ $openCount }}</span></button>
            <button type="button" aria-pressed="false" data-f="wait">Waiting for approval <span>{{ $waitingCount }}</span></button>
            <button type="button" aria-pressed="false" data-f="bad">Declined <span>{{ $deniedCount }}</span></button>
        </div>
    </div>

    @if ($sessions->isEmpty())
        <div class="rm-empty rm-glass">
            <x-icon name="monitor-up" :size="40" />
            <h3>No remote sessions yet</h3>
            <p>Open a computer under Devices and choose Remote support.</p>
            <a class="rm-capsule" data-primary href="{{ route('admin.devices') }}"><x-icon name="monitor" :size="15" /><span>All devices</span></a>
        </div>
    @else
        @if ($rmLive->isNotEmpty())
            <div class="rm-day" data-rm-live>
                <p class="rm-cap">Active and waiting</p>
                <ul class="rm-live">
                    @foreach ($rmLive as $s)
                        <li><a class="rm-call rm-glass" style="--i: {{ $loop->index }}" href="{{ route('admin.remote.sessions.show', ['id' => $s->id]) }}">
                            <span class="rm-call__top">
                                <span class="rm-glyph" data-s="{{ $rmGlyph($s) }}"><x-icon name="monitor-up" :size="20" /></span>
                                <span style="min-width:0"><strong @if (isset($devices[$s->device_id])) translate="no" @endif>{{ $devices[$s->device_id] ?? 'Removed computer' }}</strong><small>{{ $label[$s->status] ?? $s->status }}</small></span>
                            </span>
                            <small><span translate="no">{{ $people[$s->requested_by] ?? 'Unknown' }}</span> &middot; {{ $s->reason }}</small>
                        </a></li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="rm-days" data-remote-sessions-modern>
            @foreach ($rmDays as $day => $rows)
                @php $rmFirst = $rows->first()->created_at; @endphp
                <div class="rm-day" style="margin-bottom: 14px" data-rm-day>
                    <p class="rm-cap">@if ($rmFirst?->isToday())<span>Today</span>@elseif ($rmFirst?->isYesterday())<span>Yesterday</span>@else<span translate="no">{{ $day }}</span>@endif</p>
                    <ul class="rm-log rm-glass">
                        @foreach ($rows as $s)
                            <li data-grp="{{ $rmGroup($s) }}" style="--i: {{ $loop->index }}"><a href="{{ route('admin.remote.sessions.show', ['id' => $s->id]) }}" data-session-row>
                                <span class="rm-glyph" data-s="{{ $rmGlyph($s) }}"><x-icon name="monitor-up" :size="19" /></span>
                                <span style="min-width:0"><strong @if (isset($devices[$s->device_id])) translate="no" @endif>{{ $devices[$s->device_id] ?? 'Removed computer' }}</strong>
                                    <span class="rm-sub"><span translate="no">{{ $people[$s->requested_by] ?? 'Unknown' }}</span> &middot; <span translate="no">{{ ucfirst($s->provider) }} / {{ $s->method }}</span> &middot; {{ $s->reason }}</span>
                                    <span class="rm-sub">{{ $consent[$s->consent_result] ?? $s->consent_result }}</span></span>
                                <span class="rm-side">
                                    <span class="rm-chip" data-tone="{{ in_array($s->status, ['active', 'ended'], true) ? 'ok' : (in_array($s->status, ['declined', 'failed'], true) ? 'bad' : (in_array($s->status, ['awaiting_approval', 'awaiting_consent', 'ready'], true) ? 'warn' : '')) }}"><i></i><span>{{ $label[$s->status] ?? $s->status }}</span></span>
                                    <span translate="no">{{ $s->created_at?->format('H:i') }}@if ($s->ended_at && $s->started_at) &middot; {{ $s->started_at->diffInMinutes($s->ended_at) }} min @endif</span>
                                </span>
                            </a></li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </div>
        <script>
            (function () {
                var bar = document.querySelector('[data-rm-filter]'); if (!bar) return;
                bar.addEventListener('click', function (e) {
                    var b = e.target.closest('button[data-f]'); if (!b) return;
                    bar.querySelectorAll('button').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
                    var f = b.getAttribute('data-f');
                    document.querySelectorAll('[data-remote-sessions-modern] li[data-grp]').forEach(function (li) {
                        var g = li.getAttribute('data-grp');
                        li.hidden = !(f === 'all' || g === f || (f === 'open' && g === 'wait'));
                    });
                    document.querySelectorAll('[data-rm-day]').forEach(function (d) { d.hidden = !d.querySelector('li[data-grp]:not([hidden])'); });
                });
            })();
        </script>
    @endif
</section>
