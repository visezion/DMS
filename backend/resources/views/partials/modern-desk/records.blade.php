{{--
    Modern view, Records and help: the audit log as a "Timeline river" in a library style. Included by admin/audit.blade.php, so it reads
    that view's data ($logs, $userNames, $deviceNames, $filters, $users, $filtered). Real events only. Shown only in the modern view
    (.mu-only). The classic table stays below it (it has Show details and the pagination), and every card links to its row there.
    The filter capsule posts the same fields (action, user, from, to) to the same page, so the classic filter form is hidden in the
    modern view because the capsule replaces it.
--}}
@php
    $muLocale = app()->getLocale();
    $muEvents = $logs->getCollection()->values();
    $muDays = $muEvents->groupBy(fn ($log) => $log->created_at?->format('Y-m-d') ?? '0000-00-00');
    $muN = 0;
@endphp

<section class="mu-only mu-desk-records" data-mu-desk="records" aria-label="Audit timeline">
    {{-- Filter capsule: the same fields as the classic form, the same target. --}}
    <form class="mu-records-capsule" method="GET" action="{{ route('admin.audit') }}" data-mu-records-filter>
        <span class="mu-records-capsule__mark"><x-icon name="scroll-text" :size="20" /></span>
        <label class="mu-records-field"><span>Action contains</span><input name="action" value="{{ $filters['action'] }}" maxlength="120" placeholder="for example policy."></label>
        <label class="mu-records-field"><span>Done by</span>
            <select name="user"><option value="">Anyone</option>@foreach ($users as $u)<option value="{{ $u->id }}" @selected($filters['user'] === (string) $u->id)>{{ $u->name }}</option>@endforeach</select>
        </label>
        <label class="mu-records-field mu-records-field--date"><span>From</span><input type="date" name="from" value="{{ $filters['from'] }}"></label>
        <label class="mu-records-field mu-records-field--date"><span>To</span><input type="date" name="to" value="{{ $filters['to'] }}"></label>
        <button type="submit" class="mu-records-go"><x-icon name="search" :size="16" /> <span>Filter</span></button>
        @if ($filtered)<a class="mu-records-clear" href="{{ route('admin.audit') }}"><x-icon name="x" :size="15" /> <span>Clear</span></a>@endif
    </form>

    <header class="mu-records-title">
        <h2>{{ $filtered ? 'Events matching the filter' : 'The record, newest first' }}</h2>
        <p><span translate="no">{{ number_format($logs->total()) }}</span> <span>events in the log</span> <span class="mu-records-title__dot">&middot;</span> <span translate="no">{{ $muEvents->count() }}</span> <span>on this page</span></p>
    </header>

    @if ($muEvents->isEmpty())
        <div class="mu-records-empty">
            <x-icon name="scroll-text" :size="34" />
            @if ($logs->total() > 0)
                <h3>This page is past the end of the list</h3><p>Go back to the first page.</p>
            @elseif ($filtered)
                <h3>No audit event matches this filter</h3><p>Change or clear the filter.</p>
            @else
                <h3>No audit events yet</h3><p>Actions taken in the dashboard and by agents will be recorded here.</p>
            @endif
        </div>
    @else
        <div class="mu-records-river" data-mu-records-river>
            <span class="mu-records-river__line" aria-hidden="true"></span>
            @foreach ($muDays as $day => $events)
                @php
                    $first = $events->first()->created_at;
                    $dayLabel = $first ? $first->copy()->locale($muLocale)->isoFormat('dddd, LL') : '-';
                @endphp
                <div class="mu-records-day"><span class="mu-records-day__chip" translate="no">{{ $dayLabel }}</span></div>
                @foreach ($events as $log)
                    @php
                        $muN++;
                        $side = $muN % 2 === 1 ? 'l' : 'r';
                        $actor = $log->actor_user_id ? ($userNames[$log->actor_user_id] ?? null) : null;
                        $device = $log->actor_device_id ? ($deviceNames[$log->actor_device_id] ?? $log->actor_device_id) : null;
                    @endphp
                    <article class="mu-records-event" data-side="{{ $side }}" data-mu-records-event>
                        <span class="mu-records-event__node" aria-hidden="true"></span>
                        <div class="mu-records-card">
                            <p class="mu-records-card__time"><x-icon name="clock" :size="14" /> <time translate="no" datetime="{{ $log->created_at?->toIso8601String() }}">{{ $log->created_at?->format('H:i:s') }}</time></p>
                            <h3 class="mu-records-card__action" translate="no">{{ $log->action }}</h3>
                            <p class="mu-records-card__entity"><span>{{ \App\Support\AuditEntityLabels::label($log->entity_type) }}</span> @if ($log->entity_id)<span class="mu-records-card__id" translate="no">{{ \Illuminate\Support\Str::limit((string) $log->entity_id, 36) }}</span>@endif</p>
                            <p class="mu-records-card__actor">
                                <x-icon name="user" :size="14" />
                                @if ($actor)<span translate="no">{{ $actor }}</span>
                                @elseif ($log->actor_user_id)<span translate="no">{{ $log->actor_user_id }}</span>
                                @elseif ($device)<span translate="no">{{ $device }}</span>
                                @else<span>System</span>@endif
                            </p>
                            <a class="mu-records-card__more" href="#audit-event-{{ $log->id }}" data-mu-records-jump="{{ $log->id }}"><span>Full record</span> <x-icon name="arrow-right" :size="14" /></a>
                        </div>
                    </article>
                @endforeach
            @endforeach
            <span class="mu-records-river__end" aria-hidden="true"></span>
        </div>
        <p class="mu-records-foot"><a href="#audit-table"><x-icon name="history" :size="15" /> <span>Details and more pages are in the table below.</span></a></p>
    @endif
</section>

<script>
    (function () {
        // Timeline river: event cards slide in as they scroll into view (everything shows at once without IntersectionObserver).
        document.querySelectorAll('[data-mu-records-river]').forEach(function (river) {
            if (river.dataset.muRecordsReady) return;
            river.dataset.muRecordsReady = '1';
            var cards = Array.prototype.slice.call(river.querySelectorAll('[data-mu-records-event]'));
            if (!('IntersectionObserver' in window)) { cards.forEach(function (c) { c.classList.add('is-in'); }); return; }
            river.classList.add('is-armed');
            var io = new IntersectionObserver(function (entries) {
                entries.forEach(function (en) {
                    if (en.isIntersecting) { en.target.classList.add('is-in'); io.unobserve(en.target); }
                });
            }, { threshold: 0.12, rootMargin: '0px 0px -6% 0px' });
            cards.forEach(function (c) { io.observe(c); });
            // Safety: a card that never reports (a hidden scroller) still shows after a moment.
            setTimeout(function () { cards.forEach(function (c) { c.classList.add('is-in'); }); }, 4000);
        });
        // A card's link opens that event's details in the table below.
        document.querySelectorAll('[data-mu-records-jump]').forEach(function (a) {
            a.addEventListener('click', function () {
                var d = document.querySelector('details[data-audit-details="' + a.getAttribute('data-mu-records-jump') + '"]');
                if (d) d.open = true;
            });
        });
    })();
</script>

<style>
    {{-- The capsule replaces the classic filter form (same fields, same page); the table, pagination and details stay. --}}
    html[data-ui="modern"] form[data-audit-filter] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-records {
        --mu-rec-ink: #f1f5f9; --mu-rec-soft: #b6c2d0; --mu-rec-gold: rgba(255, 255, 255, .85);
        display: grid !important; grid-template-columns: minmax(0, 1fr); gap: 20px; margin-bottom: 22px; color: var(--mu-rec-ink);
        font-family: Georgia, "Times New Roman", "Noto Serif", serif;
        animation: mu-records-in .6s cubic-bezier(.2, .8, .2, 1) backwards;
    }
    @keyframes mu-records-in { from { opacity: 0; transform: translateY(16px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-desk-records a:is(:link, :visited) { color: inherit !important; text-decoration: none; }
    html[data-ui="modern"] .mu-desk-records :is(h2, h3) { margin: 0; color: #fff; font-weight: 500; letter-spacing: 0; }

    {{-- Capsule --}}
    html[data-ui="modern"] .mu-records-capsule {
        display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px 14px; padding: 12px 18px 12px 16px; border-radius: 28px;
        background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .32);
        box-shadow: 0 16px 40px rgba(0, 0, 0, .34), inset 0 1px 0 rgba(255, 255, 255, .1);
        -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px);
        animation: mu-records-drop .6s cubic-bezier(.2, .8, .2, 1) backwards;
    }
    @keyframes mu-records-drop { from { opacity: 0; transform: translateY(-18px) scale(.97); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-records-capsule__mark { display: grid; place-items: center; align-self: center; width: 42px; height: 42px; border-radius: 50%; color: var(--mu-rec-gold); background: rgba(255, 255, 255, .08); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .24); }
    html[data-ui="modern"] .mu-records-field { display: grid; gap: 3px; font-size: 12px; font-style: italic; color: var(--mu-rec-soft); min-width: 0; flex: 1 1 150px; }
    html[data-ui="modern"] .mu-records-field--date { flex: 0 1 150px; }
    html[data-ui="modern"] .mu-records-field :is(input, select) { width: 100%; padding: 8px 12px; border-radius: 12px; border: 1px solid rgba(255, 255, 255, .2); background: rgba(0, 0, 0, .25); color: #fff; font: inherit; font-style: normal; font-size: 14px; color-scheme: dark; }
    html[data-ui="modern"] .mu-records-field :is(input, select):focus { outline: 0; border-color: rgba(255, 255, 255, .55); box-shadow: 0 0 0 3px rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-records-go { display: inline-flex; align-items: center; gap: 8px; padding: 9px 20px; border-radius: 99px; border: 1px solid rgba(255, 255, 255, .4); cursor: pointer; font: inherit; font-size: 14px; font-weight: 700; background: rgba(255, 255, 255, .16); color: #fff; box-shadow: 0 6px 18px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .28); transition: transform .18s, box-shadow .18s; }
    html[data-ui="modern"] .mu-records-go:hover { transform: translateY(-2px); box-shadow: 0 10px 24px rgba(0, 0, 0, .4), inset 0 1px 0 rgba(255, 255, 255, .28); }
    html[data-ui="modern"] .mu-records-clear { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 99px; font-size: 13px; border: 1px solid rgba(255, 255, 255, .22); color: var(--mu-rec-soft); }
    html[data-ui="modern"] .mu-records-clear:hover { background: rgba(255, 255, 255, .1); }

    {{-- Title --}}
    html[data-ui="modern"] .mu-records-title { text-align: center; }
    html[data-ui="modern"] .mu-records-title h2 { font-size: 1.7rem; font-style: italic; }
    html[data-ui="modern"] .mu-records-title h2::after { content: ""; display: block; width: 120px; height: 7px; margin: 10px auto 0; border-top: 1px solid rgba(255, 255, 255, .45); border-bottom: 1px solid rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .mu-records-title p { margin: 8px 0 0; font-size: 14px; color: var(--mu-rec-soft); }
    html[data-ui="modern"] .mu-records-title__dot { margin: 0 6px; color: var(--mu-rec-gold); }

    {{-- River --}}
    html[data-ui="modern"] .mu-records-river { position: relative; display: grid; grid-template-columns: minmax(0, 1fr) 44px minmax(0, 1fr); row-gap: 14px; padding: 8px 0 18px; overflow-x: clip; }
    html[data-ui="modern"] .mu-records-river__line {
        position: absolute; left: 50%; top: 0; bottom: 0; width: 3px; transform: translateX(-50%); border-radius: 3px;
        background: linear-gradient(180deg, transparent, rgba(255, 255, 255, .5) 6%, rgba(255, 255, 255, .3) 94%, transparent);
        background-size: 100% 220px; animation: mu-records-flow 5s linear infinite;
    }
    @keyframes mu-records-flow { from { background-position: 0 0; } to { background-position: 0 220px; } }
    html[data-ui="modern"] .mu-records-river__end { grid-column: 2; justify-self: center; width: 11px; height: 11px; border-radius: 50%; background: rgba(255, 255, 255, .5); position: relative; z-index: 1; }
    html[data-ui="modern"] .mu-records-day { grid-column: 1 / -1; position: relative; z-index: 1; display: flex; justify-content: center; margin: 10px 0 4px; }
    html[data-ui="modern"] .mu-records-day__chip { padding: 7px 24px; border-radius: 99px; font-size: 14.5px; font-style: italic; letter-spacing: .04em; color: #f1f5f9; background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .2); border-top-color: rgba(255, 255, 255, .36); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); box-shadow: 0 8px 22px rgba(0, 0, 0, .35); }
    html[data-ui="modern"] .mu-records-event { position: relative; grid-column: 1 / -1; display: grid; grid-template-columns: minmax(0, 1fr) 44px minmax(0, 1fr); }
    html[data-ui="modern"] .mu-records-event > * { grid-row: 1; }
    html[data-ui="modern"] .mu-records-event__node { grid-column: 2; grid-row: auto; justify-self: center; align-self: start; margin-top: 22px; width: 15px; height: 15px; border-radius: 50%; background: rgba(20, 22, 30, .9); border: 3px solid var(--mu-rec-gold); box-shadow: 0 0 0 4px rgba(255, 255, 255, .08); position: relative; z-index: 1; }
    html[data-ui="modern"] .mu-records-event[data-side="l"] .mu-records-card { grid-column: 1; justify-self: end; text-align: right; }
    html[data-ui="modern"] .mu-records-event[data-side="r"] .mu-records-card { grid-column: 3; justify-self: start; }
    html[data-ui="modern"] .mu-records-event[data-side="l"] .mu-records-event__node, html[data-ui="modern"] .mu-records-event[data-side="r"] .mu-records-event__node { grid-column: 2; }
    html[data-ui="modern"] .mu-records-card {
        position: relative; width: min(100%, 440px); padding: 15px 20px 14px; border-radius: 6px 14px 14px 6px;
        background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px);
        border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .3); border-left: 3px solid rgba(255, 255, 255, .4);
        box-shadow: 0 14px 32px rgba(0, 0, 0, .36), inset 0 1px 0 rgba(255, 255, 255, .08);
        transition: transform .22s, border-color .22s, box-shadow .22s;
    }
    html[data-ui="modern"] .mu-records-event[data-side="l"] .mu-records-card { border-radius: 14px 6px 6px 14px; border-left-width: 1px; border-right: 3px solid rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-records-card:hover { transform: translateY(-3px); border-color: rgba(255, 255, 255, .45); box-shadow: 0 18px 38px rgba(0, 0, 0, .42); }
    html[data-ui="modern"] .mu-records-card::after { content: ""; position: absolute; top: 27px; width: 36px; height: 1px; background: linear-gradient(90deg, rgba(255, 255, 255, .5), transparent); }
    html[data-ui="modern"] .mu-records-event[data-side="r"] .mu-records-card::after { left: -37px; transform: scaleX(-1); }
    html[data-ui="modern"] .mu-records-event[data-side="l"] .mu-records-card::after { right: -37px; }
    html[data-ui="modern"] .mu-records-card p { margin: 0; }
    html[data-ui="modern"] .mu-records-card__time { display: flex; align-items: center; gap: 6px; font-size: 12.5px; font-style: italic; letter-spacing: .06em; color: var(--mu-rec-gold); }
    html[data-ui="modern"] .mu-records-event[data-side="l"] .mu-records-card__time, html[data-ui="modern"] .mu-records-event[data-side="l"] .mu-records-card__actor { justify-content: flex-end; }
    html[data-ui="modern"] .mu-records-card__action { margin: 5px 0 3px; font-size: 1.12rem; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-records-card__entity { font-size: 14px; color: var(--mu-rec-soft); text-transform: capitalize; }
    html[data-ui="modern"] .mu-records-card__id { margin-left: 6px; font-family: ui-monospace, Consolas, monospace; font-size: 11.5px; text-transform: none; opacity: .75; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-records-card__actor { display: flex; align-items: center; gap: 7px; margin-top: 8px; font-size: 14px; color: var(--mu-rec-ink); }
    html[data-ui="modern"] .mu-records-card__more { display: inline-flex; align-items: center; gap: 6px; margin-top: 10px; padding-top: 8px; border-top: 1px dotted rgba(255, 255, 255, .25); font-size: 12.5px; font-style: italic; color: var(--mu-rec-gold) !important; }
    html[data-ui="modern"] .mu-records-card__more:hover { text-decoration: underline !important; }

    {{-- Slide in on scroll (only when the script armed the river, so the cards never stay hidden). --}}
    html[data-ui="modern"] .mu-records-river.is-armed .mu-records-card { opacity: 0; }
    html[data-ui="modern"] .mu-records-river.is-armed .mu-records-event[data-side="l"] .mu-records-card { transform: translateX(-60px); }
    html[data-ui="modern"] .mu-records-river.is-armed .mu-records-event[data-side="r"] .mu-records-card { transform: translateX(60px); }
    html[data-ui="modern"] .mu-records-river.is-armed .mu-records-event__node { transform: scale(0); }
    html[data-ui="modern"] .mu-records-river.is-armed .mu-records-event.is-in .mu-records-card { opacity: 1; transform: none; transition: opacity .6s ease, transform .7s cubic-bezier(.2, .8, .2, 1), border-color .22s, box-shadow .22s; }
    html[data-ui="modern"] .mu-records-river.is-armed .mu-records-event.is-in .mu-records-event__node { transform: none; transition: transform .5s cubic-bezier(.3, 1.6, .5, 1) .1s; }
    html[data-ui="modern"] .mu-records-river.is-armed .mu-records-event.is-in .mu-records-card:hover { transform: translateY(-3px); }

    html[data-ui="modern"] .mu-records-empty { display: grid; justify-items: center; gap: 8px; padding: 30px 20px; text-align: center; color: var(--mu-rec-soft); border-radius: 16px; border: 1px dashed rgba(255, 255, 255, .28); }
    html[data-ui="modern"] .mu-records-empty .ds-icon { color: var(--mu-rec-gold); }
    html[data-ui="modern"] .mu-records-empty p { margin: 0; font-style: italic; }
    html[data-ui="modern"] .mu-records-foot { margin: 0; text-align: center; font-size: 13.5px; font-style: italic; }
    html[data-ui="modern"] .mu-records-foot a { display: inline-flex; align-items: center; gap: 7px; padding: 7px 16px; border-radius: 99px; border: 1px solid rgba(255, 255, 255, .22); color: var(--mu-rec-soft) !important; transition: background .18s; }
    html[data-ui="modern"] .mu-records-foot a:hover { background: rgba(255, 255, 255, .1); }

    @media (max-width: 860px) {
        html[data-ui="modern"] .mu-records-river { grid-template-columns: 30px minmax(0, 1fr); }
        html[data-ui="modern"] .mu-records-river__line { left: 14px; }
        html[data-ui="modern"] .mu-records-river__end { grid-column: 1; }
        html[data-ui="modern"] .mu-records-event { grid-template-columns: 30px minmax(0, 1fr); }
        html[data-ui="modern"] .mu-records-day { justify-content: flex-start; padding-left: 30px; }
        html[data-ui="modern"] .mu-records-event[data-side] .mu-records-event__node { grid-column: 1; }
        html[data-ui="modern"] .mu-records-event[data-side] .mu-records-card { grid-column: 2; justify-self: stretch; width: auto; text-align: left; border-radius: 6px 14px 14px 6px; border-right-width: 1px; border-left: 3px solid rgba(255, 255, 255, .4); }
        html[data-ui="modern"] .mu-records-event[data-side] .mu-records-card::after { display: none; }
        html[data-ui="modern"] .mu-records-event[data-side="l"] .mu-records-card__time, html[data-ui="modern"] .mu-records-event[data-side="l"] .mu-records-card__actor { justify-content: flex-start; }
        html[data-ui="modern"] .mu-records-river.is-armed .mu-records-event[data-side] .mu-records-card { transform: translateX(40px); }
        html[data-ui="modern"] .mu-records-river.is-armed .mu-records-event.is-in .mu-records-card { transform: none; }
        html[data-ui="modern"] .mu-records-capsule { border-radius: 20px; }
        html[data-ui="modern"] .mu-records-field--date { flex: 1 1 130px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-records, html[data-ui="modern"] .mu-desk-records * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-records-river.is-armed .mu-records-card { opacity: 1 !important; transform: none !important; }
        html[data-ui="modern"] .mu-records-river.is-armed .mu-records-event__node { transform: none !important; }
    }
</style>
