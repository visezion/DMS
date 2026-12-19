{{--
    Modern view, Remote support > Computer links: a pairing list. Each row ties a DMS computer to its entry in a remote tool with a wire (green once a person
    confirmed it); Confirm and Remove are the same forms as the classic table. Included by admin/remote/links.blade.php; reads $links, $devices, $can and the
    counts of that view. Modern view only (.mu-only).
--}}
<section class="mu-only rm-root" data-mu-desk="remote-links" aria-label="Computer links">
    <div class="rm-head">
        <div>
            <p class="rm-eyebrow"><x-icon name="link" :size="14" /> <span>Remote support</span></p>
            <h2>Computer links</h2>
            <p>Match remote tools to computers</p>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:8px">
            <span class="rm-chip" data-tone="ok"><i></i><span>Confirmed</span> <b>{{ $confirmedCount }}</b></span>
            <span class="rm-chip" @if ($suggestedCount > 0) data-tone="warn" @endif><i></i><span>Suggested, needs your check</span> <b>{{ $suggestedCount }}</b></span>
        </div>
    </div>
    @if ($links->isEmpty())
        <div class="rm-empty rm-glass"><x-icon name="link" :size="40" /><h3>No links yet</h3><p>Match a remote tool to your computers, or set a link on a computer's page.</p></div>
    @else
        <ul class="rm-pairs rm-glass" data-rm-pairs>
            @foreach ($links as $l)
                <li data-s="{{ $l->status }}" style="--i: {{ $loop->index }}">
                    <span class="rm-end"><strong><a href="{{ route('admin.devices.show', ['deviceId' => $l->device_id]) }}" @if (isset($devices[$l->device_id])) translate="no" @endif>{{ $devices[$l->device_id] ?? 'Removed computer' }}</a></strong><small>{{ $l->match_method }}</small></span>
                    <span class="rm-wire"><span class="rm-chip" data-tone="{{ $l->status === 'confirmed' ? 'ok' : 'warn' }}"><i></i><span>{{ $l->status === 'confirmed' ? 'Confirmed' : 'Suggested, needs your check' }}</span></span></span>
                    <span class="rm-end"><strong translate="no">{{ $l->external_name ?: $l->external_id }}</strong><small translate="no">{{ ucfirst($l->provider) }}</small></span>
                    <span class="rm-acts">
                        @if ($can['start'])
                            @if ($l->status !== 'confirmed')<form method="post" action="{{ route('admin.remote.links.confirm', ['id' => $l->id]) }}">@csrf<button class="rm-capsule" data-primary type="submit">Confirm</button></form>@endif
                            <form method="post" action="{{ route('admin.remote.links.remove', ['id' => $l->id]) }}">@csrf<button class="rm-capsule" type="submit">Remove</button></form>
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
    @endif
</section>
