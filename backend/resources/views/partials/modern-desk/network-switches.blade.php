{{--
    Modern view, Network > Switches and ports: a rack. Each switch is a 1U faceplate with rack ears, a status light, its read state and a row of port
    lights (green = port up, from one grouped query). Included by admin/network/switches.blade.php; reads $switches, $portStats, $can. Modern view only.
--}}
<section class="mu-only nt-root" data-mu-desk="network-switches" aria-label="Switches and ports">
    <div class="nt-head">
        <div>
            <p class="nt-eyebrow"><x-icon name="server" :size="14" /> <span>Network</span></p>
            <h2>Switches and ports</h2>
            <p>Switches read over SNMP</p>
        </div>
        @if ($can['manage'])<a class="nt-capsule" data-primary href="#add-switch"><x-icon name="plus" :size="15" /><span>Add a switch</span></a>@endif
    </div>

    @if ($switches->isEmpty())
        <div class="nt-empty nt-glass">
            <x-icon name="server" :size="40" />
            <h3>No switches added yet.</h3>
            <p>Add a switch below to see which device is plugged into which port.</p>
        </div>
    @else
        <ul class="nt-rack" data-net-rack>
            @foreach ($switches as $s)
                @php
                    $ntS = $s->last_poll_status === 'ok' ? 'ok' : ($s->last_poll_status === 'failed' ? 'bad' : 'warn');
                    $ntStat = $portStats[$s->id] ?? null;
                    $ntTotal = (int) ($ntStat->total ?? 0);
                    $ntUp = (int) ($ntStat->up ?? 0);
                    $ntShown = min(24, $ntTotal ?: 12);
                @endphp
                <li class="nt-unit" style="--i: {{ $loop->index }}" data-switch="{{ $s->address }}">
                    <div class="nt-unit__id">
                        <a href="{{ route('admin.network.switches.show', ['switchId' => $s->id]) }}"><span class="nt-led" data-s="{{ $ntS }}" aria-hidden="true"></span><span translate="no">{{ $s->name }}</span></a>
                        <small><span translate="no">{{ $s->address }}</span> &middot; @if ($s->last_poll_status === 'ok')<span>read</span> <span>{{ $s->last_polled_at?->diffForHumans() }}</span>@elseif ($s->last_poll_status === 'failed')<span>last read failed</span>: <span translate="no">{{ $s->last_error }}</span>@else<span>not read yet</span>@endif</small>
                        @if ($ntTotal > 0)<small>{{ $ntUp }} of {{ $ntTotal }} ports up</small>@endif
                    </div>
                    <div class="nt-unit__side">
                        <span class="nt-ports" aria-hidden="true">@for ($i = 0; $i < $ntShown; $i++)<i @if ($ntTotal > 0 && $i < min($ntShown, $ntUp)) data-s="up" @endif></i>@endfor</span>
                        @if ($can['probe'])<form method="post" action="{{ route('admin.network.switches.poll', ['switchId' => $s->id]) }}">@csrf<button type="submit" class="nt-capsule"><span>Poll now</span></button></form>@endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
