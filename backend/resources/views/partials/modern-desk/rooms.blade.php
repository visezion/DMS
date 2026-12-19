{{--
    Modern view, Rooms and network: the "Floor plan", a building floor seen from above. Included by admin/classroom/index.blade.php, so it
    reads that view's $rooms, $deviceIdsByRoom (the PCs of each room), $onlineIds, $active (the running session of a room), $next, $control,
    $can, $user. One cheap extra read, tenant-scoped like the controller's own: the hostnames of the room PCs and the name of the host of a
    running session. Shown only in the modern view (.mu-only). There it replaces the number row and the room cards (every fact of a card is
    in its room block, with the same Open room rule); the suggestions, My sessions and the tabs stay.
--}}
@php
    $muRoomCount = $rooms->count();
    $muAllLinks = $deviceIdsByRoom->flatten(1);
    $muHost = \App\Models\Device::query()->whereIn('id', $muAllLinks->pluck('device_id')->unique()->all())->pluck('hostname', 'id');
    $muLecturerIds = $active->pluck('lecturer_id')->filter()->unique()->values()->all();
    $muLecturers = $muLecturerIds === [] ? collect() : \App\Models\Identity\DirectoryUser::query()->whereIn('id', $muLecturerIds)->pluck('display_name', 'id');
    $muRunning = $rooms->filter(fn ($r) => $active->get($r->id))->count();
    $muStrict = $rooms->filter(fn ($r) => $active->get($r->id)?->exam_mode)->count();
    $muPcTotal = $muAllLinks->count();
    $muPcOnline = $muAllLinks->filter(fn ($l) => $onlineIds->has($l->device_id))->count();
    $muSeatCap = 60;
@endphp

<section class="mu-only mu-desk-rooms" data-mu-desk="rooms" aria-label="Floor plan">
    <header class="mu-rooms-head">
        <span class="mu-rooms-head__icon"><x-icon name="building-2" :size="22" /></span>
        <div class="mu-rooms-head__text">
            <h2>Floor plan</h2>
            <p>Every room seen from above. Each dot is a PC, lit while it is online.</p>
        </div>
        @if ($muRoomCount > 0)
            <ul class="mu-rooms-chips">
                <li><x-icon name="graduation-cap" :size="15" /> <strong translate="no">{{ $muRoomCount }}</strong> <span>Rooms</span></li>
                <li data-on="{{ $muRunning > 0 ? 1 : 0 }}"><x-icon name="play" :size="15" /> <strong translate="no">{{ $muRunning }}</strong> <span>Sessions running</span></li>
                <li><x-icon name="shield-check" :size="15" /> <strong translate="no">{{ $muStrict }}</strong> <span>Strict sessions</span></li>
                <li><x-icon name="monitor" :size="15" /> <strong translate="no">{{ $muPcOnline }} / {{ $muPcTotal }}</strong> <span>PCs online</span></li>
            </ul>
        @endif
    </header>

    @if ($muRoomCount > 0)
        <div class="mu-rooms-floor" data-mu-rooms-floor>
            @foreach ($rooms as $muRoom)
                @php
                    $muLinks = $deviceIdsByRoom->get($muRoom->id, collect())->sortBy(fn ($l) => ($l->seat ?? '').($muHost[$l->device_id] ?? ''))->values();
                    $muOn = $muLinks->filter(fn ($l) => $onlineIds->has($l->device_id))->count();
                    $muRun = $active->get($muRoom->id);
                    $muNext = $next->get($muRoom->id);
                    $muCanOpen = $control->canControl($user, $muRoom) || $can['view'];
                    $muState = $muRun ? ($muRun->exam_mode ? 'strict' : 'live') : 'free';
                    $muWhere = collect([$muRoom->building, $muRoom->site])->filter()->implode(', ');
                    $muHostName = $muRun && $muRun->lecturer_id ? ($muLecturers[$muRun->lecturer_id] ?? null) : null;
                    $muShown = $muLinks->take($muSeatCap);
                    $muHidden = $muLinks->count() - $muShown->count();
                    $muTag = $muCanOpen ? 'a' : 'div';
                @endphp
                <{{ $muTag }} class="mu-rooms-room" data-state="{{ $muState }}" style="--i: {{ $loop->index }}; --mu-seats: {{ $muLinks->count() }}" @if ($muCanOpen) href="{{ route('admin.classroom.room', ['roomId' => $muRoom->id]) }}" @endif>
                    <span class="mu-rooms-room__light" aria-hidden="true"></span>
                    <span class="mu-rooms-room__top">
                        <strong class="mu-rooms-room__name" translate="no">{{ $muRoom->name }}</strong>
                        <span class="mu-rooms-room__state">
                            @if ($muRun)
                                <span class="mu-rooms-pulse"></span> <span>{{ $muRun->exam_mode ? 'strict session running' : 'session running' }}</span>
                            @else
                                <span>free</span>
                            @endif
                        </span>
                    </span>
                    <span class="mu-rooms-room__where">
                        @if ($muWhere !== '')<span translate="no">{{ $muWhere }}</span>@else<span>No building set</span>@endif
                        @if ($muRoom->capacity) &middot; <span translate="no">{{ $muRoom->capacity }}</span> <span>seats</span>@endif
                    </span>
                    @if ($muLinks->isNotEmpty())
                        <span class="mu-rooms-seats">
                            @foreach ($muShown as $muLink)
                                @php $muSeatOn = $onlineIds->has($muLink->device_id); @endphp
                                <span class="mu-rooms-seat" data-on="{{ $muSeatOn ? 1 : 0 }}" style="--s: {{ $loop->index }}" title="{{ trim(($muLink->seat ? $muLink->seat.' ' : '').($muHost[$muLink->device_id] ?? '')) }}"></span>
                            @endforeach
                            @if ($muHidden > 0)<span class="mu-rooms-seats__more" translate="no">+{{ $muHidden }}</span>@endif
                        </span>
                    @endif
                    <span class="mu-rooms-room__count"><x-icon name="monitor" :size="15" /> <strong translate="no">{{ $muOn }} / {{ $muLinks->count() }}</strong> <span>PCs online</span></span>
                    <span class="mu-rooms-room__host">
                        @if ($muRun)
                            <x-icon name="user" :size="15" />
                            <span class="mu-rooms-room__hosttext">
                                @if ($muHostName)<span>Hosted by</span> <strong translate="no">{{ $muHostName }}</strong><br>@endif
                                <strong translate="no">{{ $muRun->title }}</strong> <span>until</span> <span translate="no" data-utc="{{ $muRun->ends_at->utc()->toIso8601String() }}" data-fmt="time">{{ $muRun->ends_at->timezone(config('app.timezone'))->format('H:i') }}</span>
                            </span>
                        @elseif ($muNext)
                            <x-icon name="calendar-clock" :size="15" />
                            <span class="mu-rooms-room__hosttext"><span>Next:</span> <span translate="no">{{ $muNext->title }}, <span data-utc="{{ $muNext->starts_at->utc()->toIso8601String() }}" data-fmt="datetime">{{ $muNext->starts_at->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</span></span></span>
                        @else
                            <x-icon name="circle-dashed" :size="15" />
                            <span class="mu-rooms-room__hosttext"><span>free</span></span>
                        @endif
                    </span>
                    @if ($muCanOpen)
                        <span class="mu-rooms-room__go"><span>Open room</span> <x-icon name="arrow-right" :size="15" /></span>
                    @else
                        <span class="mu-rooms-room__go mu-rooms-room__go--off"><span>Available to you while your session is running.</span></span>
                    @endif
                    <span class="mu-rooms-door" aria-hidden="true"><span class="mu-rooms-door__leaf"></span></span>
                </{{ $muTag }}>
            @endforeach
        </div>
    @else
        <div class="mu-rooms-empty">
            <svg class="mu-rooms-plan" viewBox="0 0 520 260" aria-hidden="true" focusable="false">
                <g class="mu-rooms-plan__walls">
                    <rect x="20" y="20" width="480" height="220" rx="6" pathLength="100" />
                    <path d="M180 20 V150 M180 150 H20 M340 20 V110 M340 110 H500 M340 170 V240 M260 240 V190" pathLength="100" />
                </g>
                <g class="mu-rooms-plan__doors">
                    <path d="M180 100 A28 28 0 0 1 152 128" pathLength="100" />
                    <path d="M340 80 A28 28 0 0 0 368 110" pathLength="100" />
                    <path d="M260 240 A24 24 0 0 1 284 216" pathLength="100" />
                </g>
                <g class="mu-rooms-plan__seats">
                    @foreach ([[60, 50], [90, 50], [120, 50], [150, 50], [60, 80], [90, 80], [120, 80], [150, 80], [220, 50], [250, 50], [280, 50], [310, 50], [220, 80], [250, 80], [280, 80], [310, 80], [390, 50], [420, 50], [450, 50], [390, 80], [420, 80], [450, 80], [380, 140], [410, 140], [440, 140], [470, 140], [380, 200], [410, 200], [440, 200], [470, 200]] as $muDot)
                        <circle cx="{{ $muDot[0] }}" cy="{{ $muDot[1] }}" r="4" style="--s: {{ $loop->index }}" />
                    @endforeach
                </g>
                <line class="mu-rooms-plan__scan" x1="20" y1="20" x2="20" y2="240" />
            </svg>
            <div class="mu-rooms-empty__text">
                <x-icon name="graduation-cap" :size="26" />
                <h3>No rooms yet</h3>
                <p>Add a room and its PCs under Rooms and PCs.</p>
                @if ($can['manage'] ?? false)
                    <a class="mu-rooms-cta" href="{{ route('admin.classroom.rooms') }}"><x-icon name="plus" :size="16" /> <span>Rooms and PCs</span></a>
                @endif
            </div>
        </div>
    @endif
</section>

<style>
    {{-- The floor plan shows the number row and the room cards of the classic page; suggestions, My sessions and the tabs stay. --}}
    html[data-ui="modern"] [data-room-summary],
    html[data-ui="modern"] [data-room-grid] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-rooms {
        --mu-on: 52, 211, 153; --mu-warm: 253, 224, 140; --mu-strict: 251, 191, 36;
        display: grid !important; gap: 18px; margin-bottom: 20px; padding: 20px; border-radius: 20px; color: #f1f3f6;
        border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .38);
        background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(22px) saturate(1.2); backdrop-filter: blur(22px) saturate(1.2);
        box-shadow: 0 24px 60px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .18);
        animation: mu-rooms-in .55s cubic-bezier(.2, .8, .2, 1) backwards;
    }
    @keyframes mu-rooms-in { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-desk-rooms h2, html[data-ui="modern"] .mu-desk-rooms h3 { margin: 0; color: #f8fafc; letter-spacing: -.01em; }
    html[data-ui="modern"] .mu-desk-rooms h2 { font-size: 1.35rem; font-weight: 650; }
    html[data-ui="modern"] .mu-desk-rooms a:is(:link, :visited) { color: inherit !important; text-decoration: none; }

    {{-- Head --}}
    html[data-ui="modern"] .mu-rooms-head { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-rooms-head__icon { display: grid; place-items: center; width: 46px; height: 46px; border-radius: 13px; color: #fff; background: rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .4), inset 0 0 0 1px rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-rooms-head__text p { margin: 2px 0 0; font-size: 13.5px; color: rgba(255, 255, 255, .68); }
    html[data-ui="modern"] .mu-rooms-chips { list-style: none; margin: 0 0 0 auto; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-rooms-chips li { display: inline-flex; align-items: center; gap: 7px; padding: 5px 12px; border-radius: 99px; font-size: 13px; color: rgba(255, 255, 255, .88); border: 1px solid rgba(255, 255, 255, .15); background: rgba(255, 255, 255, .04); }
    html[data-ui="modern"] .mu-rooms-chips li[data-on="1"] { border-color: rgba(255, 255, 255, .4); background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-rooms-chips strong { color: #fff; font-variant-numeric: tabular-nums; }

    {{-- The floor: rooms are blocks with thick walls --}}
    html[data-ui="modern"] .mu-rooms-floor { display: grid; grid-template-columns: repeat(auto-fill, minmax(270px, 1fr)); gap: 30px 22px; padding: 6px 4px 14px; }
    html[data-ui="modern"] .mu-rooms-room {
        position: relative; display: grid; gap: 9px; align-content: start; padding: 16px 16px 20px; border-radius: 4px 4px 4px 4px; --w: 255, 255, 255; color: rgba(255, 255, 255, .92);
        border: 2px solid rgba(var(--w), .38); border-top-color: rgba(var(--w), .6); background: rgba(255, 255, 255, .07); outline: none;
        -webkit-backdrop-filter: blur(16px); backdrop-filter: blur(16px);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .14), 0 12px 28px rgba(0, 0, 0, .25);
        animation: mu-rooms-build .7s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(.1s + var(--i, 0) * 90ms);
        transition: transform .22s, box-shadow .22s, border-color .22s;
    }
    html[data-ui="modern"] .mu-rooms-room[data-state="live"] { --mu-sd: var(--mu-on); }
    html[data-ui="modern"] .mu-rooms-room[data-state="strict"] { --mu-sd: var(--mu-strict); }
    @keyframes mu-rooms-build { from { opacity: 0; transform: scale(.88); clip-path: inset(50% 50% 50% 50%); } 70% { clip-path: inset(-20px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-rooms-room:is([data-state="live"], [data-state="strict"]) { background: rgba(255, 255, 255, .11); border-color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .mu-rooms-room__light { position: absolute; inset: 0; pointer-events: none; opacity: 0; background: radial-gradient(circle at 50% 40%, rgba(255, 255, 255, .1), transparent 70%); animation: mu-rooms-lights 1.1s ease forwards; animation-delay: calc(.5s + var(--i, 0) * 90ms); }
    html[data-ui="modern"] .mu-rooms-room[data-state="free"] .mu-rooms-room__light { display: none; }
    @keyframes mu-rooms-lights { 0% { opacity: 0; } 25% { opacity: 1; } 40% { opacity: .35; } 60% { opacity: 1; } 100% { opacity: .65; } }
    html[data-ui="modern"] a.mu-rooms-room:is(:hover, :focus-visible) { transform: translateY(-5px); border-color: rgba(255, 255, 255, .8); box-shadow: 0 18px 38px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .3); }
    html[data-ui="modern"] a.mu-rooms-room:focus-visible { outline: 2px solid rgb(var(--acc)); outline-offset: 3px; }
    html[data-ui="modern"] .mu-rooms-room > * { position: relative; }
    html[data-ui="modern"] .mu-rooms-room > .mu-rooms-room__light, html[data-ui="modern"] .mu-rooms-room > .mu-rooms-door { position: absolute; }
    html[data-ui="modern"] .mu-rooms-room__top { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
    html[data-ui="modern"] .mu-rooms-room__name { font-size: 1.05rem; color: #fff; min-width: 0; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-rooms-room__state { display: inline-flex; align-items: center; gap: 6px; flex: none; padding: 2px 10px; border-radius: 99px; font-size: 11.5px; font-weight: 600; border: 1px solid rgba(var(--w), .4); color: rgba(255, 255, 255, .92); background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mu-rooms-pulse { width: 7px; height: 7px; border-radius: 50%; background: rgb(var(--mu-sd, var(--w))); animation: mu-rooms-blink 1.3s ease-in-out infinite; }
    @keyframes mu-rooms-blink { 50% { opacity: .25; transform: scale(.7); } }
    html[data-ui="modern"] .mu-rooms-room__where { font-size: 12.5px; color: rgba(255, 255, 255, .68); }

    {{-- Seats --}}
    html[data-ui="modern"] .mu-rooms-seats { display: flex; flex-wrap: wrap; gap: 7px; padding: 10px; border-radius: 8px; background: rgba(255, 255, 255, .05); border: 1px dashed rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-rooms-seat { width: 15px; height: 15px; border-radius: 4px 4px 6px 6px; background: rgba(255, 255, 255, .12); border: 1px solid rgba(255, 255, 255, .26);
        animation: mu-rooms-seat-in .35s ease backwards; animation-delay: calc(.4s + var(--i, 0) * 90ms + var(--s, 0) * 18ms); }
    html[data-ui="modern"] .mu-rooms-seat[data-on="1"] { background: rgba(255, 255, 255, .88); border-color: #fff; }
    html[data-ui="modern"] .mu-rooms-room[data-state="live"] .mu-rooms-seat[data-on="1"], html[data-ui="modern"] .mu-rooms-room[data-state="strict"] .mu-rooms-seat[data-on="1"] { animation: mu-rooms-seat-in .35s ease backwards, mu-rooms-seat-glow 2.6s ease-in-out infinite; animation-delay: calc(.4s + var(--i, 0) * 90ms + var(--s, 0) * 18ms), calc(var(--s, 0) * -170ms); }
    @keyframes mu-rooms-seat-in { from { opacity: 0; transform: scale(.2); } }
    @keyframes mu-rooms-seat-glow { 50% { box-shadow: 0 0 8px rgba(255, 255, 255, .55); } }
    html[data-ui="modern"] .mu-rooms-seats__more { align-self: center; font-size: 12px; color: rgba(255, 255, 255, .68); }
    html[data-ui="modern"] .mu-rooms-room__count { display: flex; align-items: center; gap: 7px; font-size: 13px; color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .mu-rooms-room__count strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-rooms-room__host { display: flex; align-items: flex-start; gap: 8px; font-size: 12.5px; color: rgba(255, 255, 255, .8); padding-top: 8px; border-top: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-rooms-room__host > .ds-icon { margin-top: 2px; flex: none; color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-rooms-room__host strong { color: #fff; }
    html[data-ui="modern"] .mu-rooms-room__go { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: #fff; transition: gap .2s; }
    html[data-ui="modern"] .mu-rooms-room__go--off { font-weight: 400; font-size: 12px; color: #94a3b8; }
    html[data-ui="modern"] a.mu-rooms-room:hover .mu-rooms-room__go { gap: 11px; }

    {{-- The door: a gap in the bottom wall; the leaf swings open when the room is built, and wider when the pointer comes close --}}
    html[data-ui="modern"] .mu-rooms-door { left: 26px; bottom: -3px; width: 44px; height: 3px; background: rgba(40, 44, 54, .9); z-index: 2; }
    html[data-ui="modern"] .mu-rooms-door__leaf { position: absolute; left: 0; bottom: 0; width: 44px; height: 3px; background: rgba(255, 255, 255, .9); transform-origin: 0 50%; transform: rotate(0deg);
        animation: mu-rooms-door 1s cubic-bezier(.3, 1.4, .4, 1) forwards; animation-delay: calc(.7s + var(--i, 0) * 90ms); transition: transform .35s cubic-bezier(.3, 1.4, .4, 1); }
    @keyframes mu-rooms-door { from { transform: rotate(0deg); } to { transform: rotate(62deg); } }
    html[data-ui="modern"] a.mu-rooms-room:hover .mu-rooms-door__leaf { animation: none; transform: rotate(88deg); }

    {{-- Empty: the outline of a floor that draws itself --}}
    html[data-ui="modern"] .mu-rooms-empty { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: 24px; align-items: center; padding: 8px 4px 14px; }
    html[data-ui="modern"] .mu-rooms-plan { width: 100%; max-width: 560px; justify-self: center; height: auto; overflow: visible; }
    html[data-ui="modern"] .mu-rooms-plan :is(rect, path) { fill: none; stroke-linecap: round; stroke-linejoin: round; }
    html[data-ui="modern"] .mu-rooms-plan__walls :is(rect, path) { stroke: rgba(255, 255, 255, .85); stroke-width: 4; stroke-dasharray: 100; stroke-dashoffset: 100; animation: mu-rooms-draw 2.2s cubic-bezier(.5, 0, .2, 1) forwards .2s; }
    html[data-ui="modern"] .mu-rooms-plan__walls path { animation-delay: 1.2s; animation-duration: 1.8s; }
    html[data-ui="modern"] .mu-rooms-plan__doors path { stroke: rgba(255, 255, 255, .6); stroke-width: 2; stroke-dasharray: 100; stroke-dashoffset: 100; animation: mu-rooms-draw 1s ease forwards 2.6s; }
    @keyframes mu-rooms-draw { to { stroke-dashoffset: 0; } }
    html[data-ui="modern"] .mu-rooms-plan__seats circle { fill: rgba(255, 255, 255, .5); opacity: 0; animation: mu-rooms-dot 3s ease-in-out infinite; animation-delay: calc(2.6s + var(--s, 0) * 70ms); }
    @keyframes mu-rooms-dot { 0% { opacity: 0; transform: scale(.3); } 20%, 70% { opacity: 1; } 100% { opacity: .35; } }
    html[data-ui="modern"] .mu-rooms-plan__seats circle { transform-box: fill-box; transform-origin: center; }
    html[data-ui="modern"] .mu-rooms-plan__scan { stroke: rgba(255, 255, 255, .5); stroke-width: 1.5; animation: mu-rooms-scan 5s ease-in-out infinite 2.4s; opacity: 0; }
    @keyframes mu-rooms-scan { 0% { transform: translateX(0); opacity: 0; } 10%, 90% { opacity: 1; } 100% { transform: translateX(480px); opacity: 0; } }
    html[data-ui="modern"] .mu-rooms-empty__text { display: grid; gap: 8px; justify-items: start; animation: mu-rooms-in .6s ease backwards .5s; }
    html[data-ui="modern"] .mu-rooms-empty__text > .ds-icon { color: #fff; }
    html[data-ui="modern"] .mu-rooms-empty__text h3 { font-size: 1.25rem; }
    html[data-ui="modern"] .mu-rooms-empty__text p { margin: 0; color: rgba(255, 255, 255, .68); font-size: 14px; }
    html[data-ui="modern"] .mu-rooms-cta { display: inline-flex; align-items: center; gap: 8px; margin-top: 6px; padding: 9px 18px; border-radius: 99px; font-size: 14px; font-weight: 600; color: #fff !important; background: rgba(255, 255, 255, .16); border: 1px solid rgba(255, 255, 255, .34); border-top-color: rgba(255, 255, 255, .6); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3); transition: transform .18s, background .18s; }
    html[data-ui="modern"] .mu-rooms-cta:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .26); }

    @media (max-width: 800px) {
        html[data-ui="modern"] .mu-rooms-chips { margin-left: 0; }
        html[data-ui="modern"] .mu-rooms-empty { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 560px) {
        html[data-ui="modern"] .mu-only.mu-desk-rooms { padding: 12px; }
        html[data-ui="modern"] .mu-rooms-floor { grid-template-columns: minmax(0, 1fr); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-rooms, html[data-ui="modern"] .mu-desk-rooms * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-rooms-plan__walls :is(rect, path), html[data-ui="modern"] .mu-rooms-plan__doors path { stroke-dashoffset: 0; }
        html[data-ui="modern"] .mu-rooms-plan__seats circle { opacity: 1; }
        html[data-ui="modern"] .mu-rooms-room__light { opacity: .6; }
        html[data-ui="modern"] .mu-rooms-door__leaf { transform: rotate(62deg); }
    }
</style>
