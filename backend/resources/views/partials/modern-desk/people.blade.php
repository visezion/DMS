{{--
    Modern view, People and support: the ticket queue as an "Inbox" mail app. Included by admin/helpdesk/index.blade.php, so it reads that
    view's numbers ($openCount, $breachedCount, $unassignedCount, $mineCount, $tickets, $names, $f, $can, $priorityTone, $statusTone).
    Real data only. Shown only in the modern view (.mu-only). The classic filter form, table and pagination stay below it, because they
    hold the full filters and every page of the queue; only the four stat tiles are hidden (the mailboxes show the same four counts).
--}}
@php
    $muBox = [
        ['key' => 'open', 'label' => 'Open tickets', 'icon' => 'inbox', 'count' => $openCount, 'url' => route('admin.helpdesk.index'), 'on' => $f['status'] === 'active' && $f['who'] === '' && $f['priority'] === '' && $f['type'] === '' && $f['q'] === '', 'tone' => null],
        ['key' => 'breached', 'label' => 'SLA breached', 'icon' => 'siren', 'count' => $breachedCount, 'url' => route('admin.helpdesk.index', ['status' => 'breached']), 'on' => $f['status'] === 'breached', 'tone' => $breachedCount > 0 ? 'danger' : null],
        ['key' => 'unassigned', 'label' => 'Unassigned', 'icon' => 'user-x', 'count' => $unassignedCount, 'url' => route('admin.helpdesk.index', ['who' => 'unassigned']), 'on' => $f['who'] === 'unassigned', 'tone' => $unassignedCount > 0 ? 'warning' : null],
        ['key' => 'mine', 'label' => 'Assigned to me', 'icon' => 'user-check', 'count' => $mineCount, 'url' => route('admin.helpdesk.index', ['who' => 'mine']), 'on' => $f['who'] === 'mine', 'tone' => null],
    ];
    $muRows = $tickets->getCollection()->values();
    $muSelectable = $muRows->isNotEmpty();
    $muInitials = function ($t): string {
        $name = trim((string) ($t->requester_name ?: $t->subject));
        $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = '';
        foreach (array_slice($words, 0, 2) as $w) {
            $out .= mb_strtoupper(mb_substr(preg_replace('/[^\p{L}\p{N}]/u', '', $w) ?: '?', 0, 1));
        }

        return $out !== '' ? $out : '?';
    };
@endphp

<section class="mu-only mu-desk-people" data-mu-desk="people" aria-label="Ticket inbox">
    {{-- Mailboxes: the queue's own status and assignment filters, with the same counts the classic page shows. --}}
    <aside class="mu-people-boxes" aria-label="Mailboxes">
        <p class="mu-people-boxes__title"><x-icon name="inbox" :size="18" /> <span>Mailboxes</span></p>
        <nav class="mu-people-boxes__nav">
            @foreach ($muBox as $b)
                <a class="mu-people-box {{ $b['on'] ? 'is-on' : '' }}" href="{{ $b['url'] }}" @if ($b['on']) aria-current="page" @endif @if ($b['tone']) data-tone="{{ $b['tone'] }}" @endif>
                    <x-icon :name="$b['icon']" :size="18" />
                    <span class="mu-people-box__name">{{ $b['label'] }}</span>
                    <span class="mu-people-box__n" translate="no">{{ $b['count'] }}</span>
                </a>
            @endforeach
            <a class="mu-people-box {{ $f['status'] === 'all' ? 'is-on' : '' }}" href="{{ route('admin.helpdesk.index', ['status' => 'all']) }}">
                <x-icon name="history" :size="18" />
                <span class="mu-people-box__name">All tickets</span>
            </a>
        </nav>
        @if ($can['work'])
            <a class="mu-people-compose" href="{{ route('admin.helpdesk.create') }}"><x-icon name="plus" :size="17" /> <span>New ticket</span></a>
        @endif
    </aside>

    {{-- Conversation list: the tickets on this page of the queue. --}}
    <section class="mu-people-list" aria-label="Conversations">
        <form class="mu-people-list__search" method="get" action="{{ route('admin.helpdesk.index') }}">
            <x-icon name="search" :size="16" />
            <input type="search" name="q" value="{{ $f['q'] }}" maxlength="100" placeholder="Search tickets" aria-label="Search tickets">
            <input type="hidden" name="status" value="{{ $f['status'] }}">
            @if ($f['who'] !== '')<input type="hidden" name="who" value="{{ $f['who'] }}">@endif
            @if ($f['priority'] !== '')<input type="hidden" name="priority" value="{{ $f['priority'] }}">@endif
            @if ($f['type'] !== '')<input type="hidden" name="type" value="{{ $f['type'] }}">@endif
        </form>
        @if ($muSelectable)
            <ul class="mu-people-list__rows" role="listbox" aria-label="Tickets">
                @foreach ($muRows as $i => $t)
                    @php
                        $tone = $priorityTone[$t->priority] ?? 'neutral';
                        $who = $t->requester_name ?: ($t->requester_email ?: null);
                    @endphp
                    <li style="--mu-i: {{ min($i, 14) }}">
                        <button type="button" class="mu-people-row {{ $i === 0 ? 'is-sel' : '' }}" role="option" aria-selected="{{ $i === 0 ? 'true' : 'false' }}" data-mu-people-pick="{{ $i }}">
                            <span class="mu-people-av" style="--h: {{ crc32((string) $t->id) % 360 }}" translate="no">{{ $muInitials($t) }}</span>
                            <span class="mu-people-row__main">
                                <span class="mu-people-row__top"><strong translate="no">{{ $t->subject }}</strong><time class="mu-people-row__time" translate="no" datetime="{{ $t->created_at?->toIso8601String() }}">{{ $t->created_at?->locale(app()->getLocale())->diffForHumans(null, true, true) }}</time></span>
                                <span class="mu-people-row__sub">
                                    <span class="mu-people-row__who">@if ($who)<span translate="no">{{ $who }}</span>@else<span>No requester</span>@endif</span>
                                    <span class="mu-people-chip" data-tone="{{ $tone }}">{{ \App\Models\Helpdesk\Ticket::PRIORITIES[$t->priority] ?? $t->priority }}</span>
                                </span>
                            </span>
                        </button>
                    </li>
                @endforeach
            </ul>
        @else
            <div class="mu-people-empty">
                <svg class="mu-people-tray" viewBox="0 0 160 120" aria-hidden="true" focusable="false">
                    <ellipse class="mu-people-tray__shadow" cx="80" cy="108" rx="48" ry="6" />
                    <g class="mu-people-tray__mail">
                        <rect x="52" y="22" width="56" height="40" rx="5" />
                        <path d="M54 26 L80 46 L106 26" />
                    </g>
                    <path class="mu-people-tray__back" d="M28 66 L44 40 H116 L132 66 Z" />
                    <path class="mu-people-tray__front" d="M24 66 H62 C63 74 70 78 80 78 C90 78 97 74 98 66 H136 V96 Q136 102 130 102 H30 Q24 102 24 96 Z" />
                    <circle class="mu-people-tray__spark" cx="122" cy="30" r="3" />
                    <circle class="mu-people-tray__spark mu-people-tray__spark--b" cx="36" cy="38" r="2.4" />
                </svg>
                <h3>No tickets match</h3>
                <p>Tickets are created here, from the request form, and automatically from critical protection, security and patch events.</p>
                @if ($can['work'])<a class="mu-people-compose" href="{{ route('admin.helpdesk.create') }}"><x-icon name="plus" :size="17" /> <span>New ticket</span></a>@endif
            </div>
        @endif
    </section>

    {{-- Reading pane: the picked ticket (the first one at the start), with a button to its page. --}}
    <article class="mu-people-read" aria-label="Reading pane" aria-live="polite">
        @if ($muSelectable)
            @foreach ($muRows as $i => $t)
                @php
                    $tone = $priorityTone[$t->priority] ?? 'neutral';
                    $sTone = $statusTone[$t->status] ?? 'neutral';
                    $who = $t->requester_name ?: ($t->requester_email ?: null);
                    $assignee = $names[$t->assignee_user_id] ?? $t->team;
                    $blurb = \Illuminate\Support\Str::limit(trim((string) $t->description), 320);
                @endphp
                <div class="mu-people-pane" data-mu-people-pane="{{ $i }}" @if ($i !== 0) hidden @endif>
                    <header class="mu-people-pane__head">
                        <span class="mu-people-av mu-people-av--lg" style="--h: {{ crc32((string) $t->id) % 360 }}" translate="no">{{ $muInitials($t) }}</span>
                        <div>
                            <p class="mu-people-pane__ref" translate="no">{{ $t->reference() }}</p>
                            <h3 translate="no">{{ $t->subject }}</h3>
                            <p class="mu-people-pane__from">@if ($who)<span>From</span> <span translate="no">{{ $who }}</span>@else<span>No requester</span>@endif</p>
                        </div>
                    </header>
                    <div class="mu-people-pane__chips">
                        <span class="mu-people-chip" data-tone="{{ $tone }}">{{ \App\Models\Helpdesk\Ticket::PRIORITIES[$t->priority] ?? $t->priority }}</span>
                        <span class="mu-people-chip" data-tone="{{ $sTone }}">{{ \App\Models\Helpdesk\Ticket::statusLabel($t->status) }}</span>
                        <span class="mu-people-chip" data-tone="neutral">{{ \App\Models\Helpdesk\Ticket::TYPES[$t->type] ?? $t->type }}</span>
                        @if ($t->resolve_breached)<span class="mu-people-chip" data-tone="danger">Breached</span>@endif
                        @if ($t->occurrences > 1)<span class="mu-people-chip" data-tone="neutral" translate="no">x{{ $t->occurrences }}</span>@endif
                    </div>
                    @if ($blurb !== '')<p class="mu-people-pane__body" translate="no">{{ $blurb }}</p>@endif
                    <dl class="mu-people-pane__facts">
                        <div><dt>Assigned</dt><dd>@if ($assignee)<span translate="no">{{ $assignee }}</span>@else<span>Unassigned</span>@endif</dd></div>
                        <div><dt>Resolve by</dt><dd>@if ($t->resolve_due_at)<span translate="no">{{ $t->resolve_due_at->isoFormat('lll') }}</span>@else<span>No target</span>@endif</dd></div>
                        <div><dt>Opened</dt><dd><span translate="no">{{ $t->created_at?->isoFormat('lll') }}</span></dd></div>
                    </dl>
                    <a class="mu-people-open" href="{{ route('admin.helpdesk.show', ['ticketId' => $t->id]) }}"><span>Open ticket</span> <x-icon name="arrow-right" :size="17" /></a>
                </div>
            @endforeach
        @else
            <div class="mu-people-read__idle">
                <x-icon name="mail" :size="34" />
                <p>Nothing to read yet</p>
            </div>
        @endif
    </article>
</section>

<script>
    (function () {
        // Inbox: picking a conversation shows its summary in the reading pane (a click, or the arrow keys inside the list).
        document.querySelectorAll('[data-mu-desk="people"]').forEach(function (box) {
            if (box.dataset.muPeopleReady) return;
            box.dataset.muPeopleReady = '1';
            var rows = Array.prototype.slice.call(box.querySelectorAll('[data-mu-people-pick]'));
            var panes = Array.prototype.slice.call(box.querySelectorAll('[data-mu-people-pane]'));
            var pick = function (row, focus) {
                rows.forEach(function (r) {
                    var on = r === row;
                    r.classList.toggle('is-sel', on);
                    r.setAttribute('aria-selected', on ? 'true' : 'false');
                });
                panes.forEach(function (p) {
                    var on = p.getAttribute('data-mu-people-pane') === row.getAttribute('data-mu-people-pick');
                    p.hidden = !on;
                });
                if (focus) row.focus();
            };
            rows.forEach(function (row, i) {
                row.addEventListener('click', function () { pick(row, false); });
                row.addEventListener('keydown', function (e) {
                    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
                    e.preventDefault();
                    var next = rows[i + (e.key === 'ArrowDown' ? 1 : -1)];
                    if (next) pick(next, true);
                });
            });
        });
    })();
</script>

<style>
    {{-- The four stat tiles are the mailboxes now; the filter form, the table and the pages stay as they are. --}}
    html[data-ui="modern"] [data-helpdesk-page] > [data-helpdesk-summary] { display: none !important; }
    @if (! $muSelectable)
    html[data-ui="modern"] [data-helpdesk-page] .ds-card .ds-empty { display: none !important; }
    @endif

    html[data-ui="modern"] .mu-only.mu-desk-people {
        display: grid !important; gap: 14px; margin-bottom: 18px; color: #e6f1f8;
        grid-template-columns: 230px minmax(300px, 400px) minmax(0, 1fr); height: clamp(430px, 62vh, 620px);
    }
    html[data-ui="modern"] .mu-desk-people :is(.mu-people-boxes, .mu-people-list, .mu-people-read) {
        position: relative; min-height: 0; min-width: 0; border-radius: 20px; border: 1px solid rgba(160, 220, 245, .16);
        background: linear-gradient(165deg, rgba(18, 34, 48, .66), rgba(8, 16, 26, .76));
        -webkit-backdrop-filter: blur(16px) saturate(1.2); backdrop-filter: blur(16px) saturate(1.2);
        box-shadow: 0 18px 44px rgba(0, 0, 0, .34), inset 0 1px 0 rgba(255, 255, 255, .08);
        animation: mu-people-slide .55s cubic-bezier(.2, .8, .2, 1) both;
    }
    html[data-ui="modern"] .mu-desk-people .mu-people-list { animation-delay: .09s; }
    html[data-ui="modern"] .mu-desk-people .mu-people-read { animation-delay: .18s; }
    @keyframes mu-people-slide { from { opacity: 0; transform: translateX(-26px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-desk-people a:is(:link, :visited) { color: inherit !important; text-decoration: none; }
    html[data-ui="modern"] .mu-desk-people h3 { margin: 0; color: #f8fbff; }

    {{-- Mailboxes --}}
    html[data-ui="modern"] .mu-people-boxes { display: flex; flex-direction: column; gap: 8px; padding: 16px 12px; overflow: auto; }
    html[data-ui="modern"] .mu-people-boxes__title { display: flex; align-items: center; gap: 10px; margin: 2px 8px 6px; font-size: 15px; font-weight: 600; color: #f1f7fc; }
    html[data-ui="modern"] .mu-people-boxes__nav { display: flex; flex-direction: column; gap: 3px; }
    html[data-ui="modern"] .mu-people-box { display: flex; align-items: center; gap: 12px; padding: 11px 12px; border-radius: 12px; border: 1px solid transparent; font-size: 14.5px; color: #d6e4ef; transition: background .18s, border-color .18s, transform .18s, box-shadow .18s; }
    html[data-ui="modern"] .mu-people-box:hover { background: rgba(255, 255, 255, .06); transform: translateX(3px); }
    html[data-ui="modern"] .mu-people-box.is-on { color: #fff; background: rgba(var(--acc), .15); border-color: rgba(var(--acc), .65); box-shadow: 0 0 18px rgba(var(--acc), .2), inset 0 0 12px rgba(var(--acc), .1); }
    html[data-ui="modern"] .mu-people-box__name { flex: 1 1 auto; min-width: 0; }
    html[data-ui="modern"] .mu-people-box__n { min-width: 26px; padding: 2px 8px; border-radius: 99px; text-align: center; font-size: 12.5px; font-weight: 700; font-variant-numeric: tabular-nums; background: rgba(255, 255, 255, .1); color: #fff; }
    html[data-ui="modern"] .mu-people-box[data-tone="danger"] .mu-people-box__n { background: rgba(244, 63, 94, .3); color: #ffd3da; animation: mu-people-pulse 2.2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-people-box[data-tone="warning"] .mu-people-box__n { background: rgba(245, 158, 11, .28); color: #ffe7b0; }
    @keyframes mu-people-pulse { 50% { box-shadow: 0 0 0 5px rgba(244, 63, 94, 0); } 0% { box-shadow: 0 0 0 0 rgba(244, 63, 94, .5); } }
    html[data-ui="modern"] .mu-people-compose { display: inline-flex; align-items: center; justify-content: center; gap: 8px; margin-top: auto; padding: 11px 14px; border-radius: 13px; font-size: 14.5px; font-weight: 650; background: rgb(var(--acc)); color: var(--acc-on, #04161f) !important; box-shadow: 0 8px 22px rgba(var(--acc), .35); transition: transform .18s, box-shadow .18s; }
    html[data-ui="modern"] .mu-people-compose:hover { transform: translateY(-2px); box-shadow: 0 12px 28px rgba(var(--acc), .5); }

    {{-- Conversation list --}}
    html[data-ui="modern"] .mu-people-list { display: flex; flex-direction: column; overflow: hidden; }
    html[data-ui="modern"] .mu-people-list__search { display: flex; align-items: center; gap: 10px; margin: 12px 12px 6px; padding: 9px 14px; border-radius: 99px; background: rgba(0, 0, 0, .28); border: 1px solid rgba(255, 255, 255, .12); color: #9fb6c8; }
    html[data-ui="modern"] .mu-people-list__search:focus-within { border-color: rgba(var(--acc), .7); box-shadow: 0 0 14px rgba(var(--acc), .25); }
    html[data-ui="modern"] .mu-people-list__search input[type="search"] { flex: 1 1 auto; min-width: 0; border: 0; outline: 0; background: none; color: #fff; font: inherit; font-size: 14px; box-shadow: none; padding: 0; }
    html[data-ui="modern"] .mu-people-list__rows { list-style: none; margin: 0; padding: 6px 8px 10px; overflow-y: auto; flex: 1 1 auto; display: grid; gap: 4px; align-content: start; }
    html[data-ui="modern"] .mu-people-list__rows li { animation: mu-people-row-in .5s cubic-bezier(.2, .8, .2, 1) both; animation-delay: calc(var(--mu-i, 0) * 45ms + .25s); }
    @keyframes mu-people-row-in { from { opacity: 0; transform: translateX(-18px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-people-row { position: relative; display: flex; align-items: center; gap: 12px; width: 100%; padding: 11px 12px; border-radius: 14px; border: 1px solid transparent; background: none; color: inherit; font: inherit; text-align: left; cursor: pointer; transition: background .18s, border-color .18s, box-shadow .18s; }
    html[data-ui="modern"] .mu-people-row:hover { background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-people-row.is-sel { background: rgba(var(--acc), .14); border-color: rgba(var(--acc), .7); box-shadow: 0 0 20px rgba(var(--acc), .3), inset 0 0 14px rgba(var(--acc), .12); animation: mu-people-glow 2.8s ease-in-out infinite; }
    @keyframes mu-people-glow { 50% { box-shadow: 0 0 30px rgba(var(--acc), .45), inset 0 0 18px rgba(var(--acc), .18); } }
    html[data-ui="modern"] .mu-people-av { flex: none; display: grid; place-items: center; width: 42px; height: 42px; border-radius: 50%; font-size: 14px; font-weight: 700; color: #fff; letter-spacing: .02em; background: linear-gradient(135deg, hsl(var(--h) 62% 46%), hsl(calc(var(--h) + 40) 66% 34%)); box-shadow: 0 4px 12px rgba(0, 0, 0, .35), inset 0 0 0 1px rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .mu-people-av--lg { width: 56px; height: 56px; font-size: 18px; }
    html[data-ui="modern"] .mu-people-row__main { display: grid; gap: 4px; min-width: 0; flex: 1 1 auto; }
    html[data-ui="modern"] .mu-people-row__top { display: flex; align-items: baseline; gap: 8px; }
    html[data-ui="modern"] .mu-people-row__top strong { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 14.5px; color: #fff; font-weight: 600; }
    html[data-ui="modern"] .mu-people-row__time { flex: none; font-size: 12px; color: #8fa8bb; }
    html[data-ui="modern"] .mu-people-row__sub { display: flex; align-items: center; gap: 8px; min-width: 0; }
    html[data-ui="modern"] .mu-people-row__who { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13px; color: #aebfce; }
    html[data-ui="modern"] .mu-people-chip { display: inline-flex; align-items: center; flex: none; padding: 2px 10px; border-radius: 99px; font-size: 11.5px; font-weight: 650; color: #e2ecf4; background: rgba(148, 163, 184, .2); border: 1px solid rgba(148, 163, 184, .3); }
    html[data-ui="modern"] .mu-people-chip[data-tone="danger"] { background: rgba(244, 63, 94, .22); border-color: rgba(251, 113, 133, .55); color: #ffd6dc; }
    html[data-ui="modern"] .mu-people-chip[data-tone="warning"] { background: rgba(245, 158, 11, .2); border-color: rgba(251, 191, 36, .5); color: #ffeab8; }
    html[data-ui="modern"] .mu-people-chip[data-tone="info"] { background: rgba(56, 189, 248, .18); border-color: rgba(125, 211, 252, .5); color: #d3f0ff; }
    html[data-ui="modern"] .mu-people-chip[data-tone="success"] { background: rgba(52, 211, 153, .18); border-color: rgba(52, 211, 153, .5); color: #c9f7e4; }

    {{-- Empty inbox: an animated tray --}}
    html[data-ui="modern"] .mu-people-empty { flex: 1 1 auto; display: grid; place-content: center; justify-items: center; gap: 10px; padding: 18px 22px; text-align: center; }
    html[data-ui="modern"] .mu-people-empty h3 { font-size: 1.2rem; font-weight: 600; }
    html[data-ui="modern"] .mu-people-empty p { margin: 0; max-width: 300px; font-size: 13.5px; line-height: 1.5; color: #a9bdcd; }
    html[data-ui="modern"] .mu-people-empty .mu-people-compose { margin-top: 6px; }
    html[data-ui="modern"] .mu-people-tray { width: 170px; height: auto; overflow: visible; }
    html[data-ui="modern"] .mu-people-tray__shadow { fill: rgba(0, 0, 0, .35); animation: mu-people-shadow 3.4s ease-in-out infinite; transform-origin: 80px 108px; }
    html[data-ui="modern"] .mu-people-tray__back { fill: rgba(var(--acc), .14); stroke: rgba(var(--acc), .6); stroke-width: 2; stroke-linejoin: round; }
    html[data-ui="modern"] .mu-people-tray__front { fill: rgba(14, 30, 44, .94); stroke: rgb(var(--acc)); stroke-width: 2.4; stroke-linejoin: round; filter: drop-shadow(0 0 7px rgba(var(--acc), .55)); }
    html[data-ui="modern"] .mu-people-tray__mail { fill: rgba(var(--acc), .22); stroke: rgb(var(--acc)); stroke-width: 2; stroke-linejoin: round; stroke-linecap: round; animation: mu-people-drop 3.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-people-tray__mail path { fill: none; }
    html[data-ui="modern"] .mu-people-tray__spark { fill: rgb(var(--acc)); animation: mu-people-twinkle 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-people-tray__spark--b { animation-delay: 1.1s; }
    @keyframes mu-people-drop { 0%, 100% { transform: translateY(-14px); opacity: 0; } 25% { opacity: 1; } 55%, 85% { transform: translateY(6px); opacity: 1; } 95% { opacity: 0; } }
    @keyframes mu-people-shadow { 0%, 100% { transform: scaleX(.8); opacity: .5; } 55% { transform: scaleX(1); opacity: 1; } }
    @keyframes mu-people-twinkle { 0%, 100% { opacity: .15; transform: scale(.6); } 50% { opacity: 1; transform: scale(1.3); } }

    {{-- Reading pane --}}
    html[data-ui="modern"] .mu-people-read { overflow: auto; padding: 22px 24px; }
    html[data-ui="modern"] .mu-people-pane { display: grid; gap: 16px; align-content: start; animation: mu-people-pane-in .42s cubic-bezier(.2, .8, .2, 1) both; }
    html[data-ui="modern"] .mu-people-pane[hidden] { display: none; }
    @keyframes mu-people-pane-in { from { opacity: 0; transform: translateX(30px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-people-pane__head { display: flex; align-items: center; gap: 16px; padding-bottom: 16px; border-bottom: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-people-pane__head > div { min-width: 0; }
    html[data-ui="modern"] .mu-people-pane__head h3 { font-size: 1.35rem; font-weight: 650; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-people-pane__ref { margin: 0 0 3px; font-size: 12.5px; letter-spacing: .08em; color: rgb(var(--acc)); font-weight: 650; }
    html[data-ui="modern"] .mu-people-pane__from { margin: 4px 0 0; font-size: 13.5px; color: #aebfce; }
    html[data-ui="modern"] .mu-people-pane__chips { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-people-pane__body { margin: 0; padding: 14px 16px; border-radius: 14px; background: rgba(0, 0, 0, .22); border: 1px solid rgba(255, 255, 255, .08); font-size: 14px; line-height: 1.6; color: #d6e4ef; overflow-wrap: anywhere; white-space: pre-line; }
    html[data-ui="modern"] .mu-people-pane__facts { margin: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; }
    html[data-ui="modern"] .mu-people-pane__facts div { padding: 10px 14px; border-radius: 12px; background: rgba(255, 255, 255, .045); border: 1px solid rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mu-people-pane__facts dt { font-size: 12px; color: #8fa8bb; margin-bottom: 3px; }
    html[data-ui="modern"] .mu-people-pane__facts dd { margin: 0; font-size: 14px; color: #fff; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-people-open { justify-self: start; display: inline-flex; align-items: center; gap: 9px; padding: 11px 22px; border-radius: 13px; font-size: 14.5px; font-weight: 650; background: rgb(var(--acc)); color: var(--acc-on, #04161f) !important; box-shadow: 0 8px 22px rgba(var(--acc), .35); transition: transform .18s, box-shadow .18s; }
    html[data-ui="modern"] .mu-people-open:hover { transform: translateY(-2px); box-shadow: 0 12px 30px rgba(var(--acc), .5); }
    html[data-ui="modern"] .mu-people-open .ds-icon { transition: transform .18s; }
    html[data-ui="modern"] .mu-people-open:hover .ds-icon { transform: translateX(4px); }
    html[data-ui="modern"] .mu-people-read__idle { height: 100%; display: grid; place-content: center; justify-items: center; gap: 8px; color: #8fa8bb; }
    html[data-ui="modern"] .mu-people-read__idle p { margin: 0; font-size: 14px; }

    @media (max-width: 1280px) {
        html[data-ui="modern"] .mu-only.mu-desk-people { grid-template-columns: 210px minmax(0, 1fr); height: auto; }
        html[data-ui="modern"] .mu-people-read { grid-column: 1 / -1; }
        html[data-ui="modern"] .mu-people-list { max-height: 520px; }
    }
    @media (max-width: 760px) {
        html[data-ui="modern"] .mu-only.mu-desk-people { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-people-boxes__nav { flex-direction: row; flex-wrap: wrap; }
        html[data-ui="modern"] .mu-people-boxes__nav .mu-people-box { flex: 1 1 calc(50% - 4px); }
        html[data-ui="modern"] .mu-people-compose { margin-top: 4px; }
        html[data-ui="modern"] .mu-people-list { max-height: 440px; }
        html[data-ui="modern"] .mu-people-read { padding: 16px; }
        html[data-ui="modern"] .mu-people-pane__head { flex-direction: column; align-items: flex-start; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-people, html[data-ui="modern"] .mu-desk-people * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-people-tray__mail { transform: translateY(6px); }
    }
</style>
