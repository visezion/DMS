{{--
    Modern view, Helpdesk ticket: "The thread". A ticket reads like a conversation in a messages app: a glass header (who asked, the state, the
    two SLA clocks), the requester's own words as the first bubble, then public replies as light bubbles on the right and internal notes as dashed
    bubbles on the left, with the reply bar docked at the bottom of the thread. The workflow, device, knowledge base and attachments are an
    "Info" column of inset grouped lists. Included by admin/helpdesk/show.blade.php, so it reads that view's $ticket, $assignee, $slaLine,
    $priorityTone. It adds no form: every form of the page is the classic one, restyled by the rules below (data-ticket-layout / -main / -side),
    so routes, fields, CSRF and the password confirmation of the change approval are unchanged. Shown only in the modern view (.mu-only); it
    replaces the classic summary box (data-ticket-summary).
--}}
@php
    $thWho = trim((string) ($ticket->requester_name ?: $ticket->requester_email));
    $thWords = preg_split('/\s+/u', $thWho, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $thInitials = '';
    foreach (array_slice($thWords, 0, 2) as $w) {
        $thInitials .= mb_strtoupper(mb_substr(preg_replace('/[^\p{L}\p{N}]/u', '', $w) ?: '?', 0, 1));
    }
    $thBreached = $ticket->response_breached || $ticket->resolve_breached;
    $thTone = $thBreached ? 'bad' : (in_array($ticket->status, ['resolved', 'closed'], true) ? 'ok' : ($ticket->status === 'pending' ? 'warn' : 'plain'));
    $thPriorityMark = ['critical' => 'bad', 'high' => 'warn'][$ticket->priority] ?? 'plain';
@endphp

<header class="mu-only hd-th" data-mu-desk="helpdesk-ticket" data-tone="{{ $thTone }}" aria-label="Ticket">
    <div class="hd-th__top">
        <span class="hd-th__av" aria-hidden="true" translate="no">{{ $thInitials !== '' ? $thInitials : '?' }}</span>
        <div class="hd-th__who">
            <strong translate="no">@if ($ticket->requester_name){{ $ticket->requester_name }}@elseif ($ticket->requester_email){{ $ticket->requester_email }}@else<span>Unknown</span>@endif</strong>
            <span class="hd-th__sub">@if ($ticket->requester_name && $ticket->requester_email)<span translate="no">{{ $ticket->requester_email }}</span> · @endif<span>Assigned</span>: @if ($assignee)<span translate="no">{{ $assignee->name }}</span>@else<span>Nobody</span>@endif @if ($ticket->team)(<span translate="no">{{ $ticket->team }}</span>)@endif</span>
        </div>
        <span class="hd-th__state" data-tone="{{ $thTone }}" data-ticket-status><i aria-hidden="true"></i>{{ \App\Models\Helpdesk\Ticket::statusLabel($ticket->status) }}</span>
    </div>

    <div class="hd-th__chips">
        <span class="hd-chip" data-tone="{{ $thPriorityMark }}"><i aria-hidden="true"></i><span>{{ \App\Models\Helpdesk\Ticket::PRIORITIES[$ticket->priority] ?? $ticket->priority }} priority</span></span>
        @if ($ticket->requester_directory_user_id)<span class="hd-chip" data-tone="ok"><i aria-hidden="true"></i><span>Directory</span></span>@endif
        @if ($ticket->response_breached)<span class="hd-chip" data-tone="bad"><i aria-hidden="true"></i><span>Response SLA breached</span></span>@endif
        @if ($ticket->resolve_breached)<span class="hd-chip" data-tone="bad"><i aria-hidden="true"></i><span>Resolution SLA breached</span></span>@endif
        @if ($ticket->occurrences > 1)<span class="hd-chip" data-tone="warn"><i aria-hidden="true"></i><span>Happened {{ $ticket->occurrences }} times</span></span>@endif
    </div>

    <div class="hd-th__clocks">
        <div class="hd-clock" data-tone="{{ $ticket->response_breached ? 'bad' : ($ticket->first_response_at ? 'ok' : 'plain') }}">
            <span class="hd-clock__k">First response due</span>
            <span class="hd-clock__v">{{ $slaLine($ticket->response_due_at, $ticket->response_breached, $ticket->first_response_at) }}</span>
        </div>
        <div class="hd-clock" data-tone="{{ $ticket->resolve_breached ? 'bad' : ($ticket->resolved_at ? 'ok' : 'plain') }}">
            <span class="hd-clock__k">Resolution due</span>
            <span class="hd-clock__v">{{ $slaLine($ticket->resolve_due_at, $ticket->resolve_breached, $ticket->resolved_at) }}</span>
        </div>
    </div>

    @if ($ticket->description)
        <p class="hd-th__first" translate="no">{{ $ticket->description }}</p>
    @endif
</header>

<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th.mu-only { display: grid !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-summary] { display: none !important; }

    {{-- Header --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th {
        position: relative; isolation: isolate; display: grid; gap: 16px; padding: 22px 24px; border-radius: var(--lg-r-xl); color: var(--lg-text); font-family: var(--lg-font);
        background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur);
        border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: hd-rise .6s var(--lg-spring) backwards;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th__top { display: flex; align-items: center; gap: 14px; min-width: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th__av { flex: none; width: 54px; height: 54px; border-radius: 50%; display: grid; place-items: center; font-size: 19px; font-weight: 700; letter-spacing: -.02em; color: var(--lg-on-light);
        background: linear-gradient(160deg, #fafafa, #c9c9d0); box-shadow: 0 6px 16px rgba(0, 0, 0, .3), inset 0 1px 0 #fff; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th__who { display: grid; min-width: 0; flex: 1 1 auto; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th__who strong { font-size: 19px; font-weight: 650; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th__sub { font-size: 13.5px; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th__state { flex: none; display: inline-flex; align-items: center; gap: 8px; padding: 8px 16px; border-radius: 999px; font-size: 14px; font-weight: 650; background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th i, html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-chip i { width: 9px; height: 9px; border-radius: 50%; background: #d4d4d8; flex: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.hd-th__state, .hd-chip, .hd-clock)[data-tone="ok"] i { background: var(--lg-ok); box-shadow: 0 0 0 4px rgba(52, 211, 153, .18); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.hd-th__state, .hd-chip, .hd-clock)[data-tone="warn"] i { background: var(--lg-warn); box-shadow: 0 0 0 4px rgba(251, 191, 36, .18); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.hd-th__state, .hd-chip, .hd-clock)[data-tone="bad"] i { background: var(--lg-bad); box-shadow: 0 0 0 4px rgba(251, 113, 133, .2); animation: hd-pulse 1.8s ease-in-out infinite; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th__chips { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-chip { display: inline-flex; align-items: center; gap: 8px; padding: 6px 14px; border-radius: 999px; font-size: 13px; font-weight: 600; background: var(--lg-control); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th__clocks { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-clock { display: grid; gap: 2px; padding: 12px 16px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .07); border: 1px solid var(--lg-sep); min-width: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-clock[data-tone="bad"] { border-color: rgba(251, 113, 133, .5); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-clock__k { font-size: 12px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-clock__v { font-size: 15px; font-weight: 600; overflow-wrap: anywhere; }
    {{-- The requester's own words: the first message of the thread. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th__first { position: relative; margin: 4px 0 0; padding: 14px 18px; max-width: min(100%, 680px); white-space: pre-line; font-size: 16px; line-height: 1.5; color: var(--lg-text);
        background: rgba(255, 255, 255, .1); border: 1px solid var(--lg-sep); border-radius: 22px 22px 22px 6px; overflow-wrap: anywhere; }

    {{-- Two columns: the thread, and the Info column of inset grouped lists. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-layout] { align-items: start; }
    @media (min-width: 1024px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-layout] { grid-template-columns: minmax(0, 1fr) 340px; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-layout] > [data-ticket-main] { grid-column: auto; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] { position: sticky; top: 8px; }
    }

    {{-- Thread --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-comments] { background: transparent !important; border: 0 !important; box-shadow: none !important; -webkit-backdrop-filter: none !important; backdrop-filter: none !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-comments] > .ds-card__header { border: 0; padding: 0 6px 6px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-comments] > .ds-card__body { padding: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-comments] ul { display: flex; flex-direction: column; gap: 10px; margin: 0; padding: 0; list-style: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment] { position: relative; max-width: min(88%, 640px); padding: 12px 16px; border-radius: 22px 22px 22px 6px; font-size: 15px; line-height: 1.5;
        animation: hd-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--n, 0) * 60ms); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment] > p:first-child { margin: 0 0 4px; font-size: 12px; color: var(--lg-text-3) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment] > p:first-child strong { color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app li.rounded-xl[data-comment][data-visibility="public"] { align-self: flex-end; border-radius: 22px 22px 6px 22px; background: rgba(245, 245, 247, .94) !important; border: 0 !important; color: var(--lg-on-light) !important; box-shadow: 0 8px 22px rgba(0, 0, 0, .26); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app li.rounded-xl[data-comment][data-visibility="public"] > p:first-child { color: rgba(11, 11, 15, .6) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app li.rounded-xl[data-comment][data-visibility="public"] > p:first-child strong { color: var(--lg-on-light); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app li.rounded-xl[data-comment][data-visibility="internal"] { align-self: flex-start; background: rgba(255, 255, 255, .06) !important; border: 1px dashed rgba(255, 255, 255, .34) !important; border-left-color: rgba(255, 255, 255, .34) !important; color: var(--lg-text) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app li.rounded-xl[data-comment][data-visibility="internal"]::before { content: ""; position: absolute; top: 16px; left: -14px; width: 8px; height: 8px; border-radius: 50%; background: var(--lg-warn); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment] form { margin-top: 8px; }

    {{-- Reply bar, docked under the thread --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment-form] { position: sticky; bottom: 10px; z-index: 5; display: grid; gap: 10px; margin-top: 14px !important; padding: 12px; border-radius: 28px;
        background: rgba(20, 20, 26, .9); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment-form] textarea { background: transparent !important; border: 0 !important; box-shadow: none !important; min-height: 72px; resize: vertical; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment-form] > div { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment-form] select { border-radius: 999px !important; min-height: 40px !important; max-width: 100%; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment-form] button[type="submit"] { border-radius: 999px; min-height: 42px; padding: 0 22px; font-weight: 650; background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; border: 0 !important; transition: transform .25s var(--lg-spring); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment-form] button[type="submit"]:active { transform: scale(.97); }

    {{-- Change approval: a sheet that cannot be missed --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-change-approval] { border-radius: var(--lg-r-lg); background: var(--lg-fill), var(--lg-tint) !important; border: 1px solid rgba(251, 191, 36, .55) !important; box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text); }

    {{-- History: quiet --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-history] { background: transparent !important; border: 0 !important; box-shadow: none !important; backdrop-filter: none !important; -webkit-backdrop-filter: none !important; opacity: .92; }

    {{-- Info column: inset grouped lists --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] > .ds-card { border-radius: var(--lg-r-lg); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur);
        border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: hd-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] > .ds-card:nth-child(2) { animation-delay: .06s; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] > .ds-card:nth-child(3) { animation-delay: .12s; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] > .ds-card:nth-child(4) { animation-delay: .18s; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] .ds-card__header { padding-bottom: 4px; border: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] .ds-card__title { font-size: 13px; font-weight: 650; letter-spacing: .05em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] ul:not([class*="grid"]) > li { padding: 9px 0; border-top: 1px solid var(--lg-sep); margin: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] ul:not([class*="grid"]) > li:first-child { border-top: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] form { display: grid; gap: 10px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] form.flex { display: flex; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] form.inline { display: inline; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] label { font-size: 12.5px; font-weight: 600; color: var(--lg-text-2) !important; display: grid; gap: 5px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] .pr-btn { justify-self: start; border-radius: 999px; min-height: 38px; padding: 0 18px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] a:not(.pr-btn) { color: var(--lg-text) !important; text-underline-offset: 3px; }

    @keyframes hd-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes hd-pulse { 0%, 100% { box-shadow: 0 0 0 4px rgba(251, 113, 133, .2); } 50% { box-shadow: 0 0 0 8px rgba(251, 113, 133, 0); } }
    @media (max-width: 640px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th { padding: 18px; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th__top { flex-wrap: wrap; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th__clocks { grid-template-columns: 1fr; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment] { max-width: 100%; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th, html[data-ui="modern"][data-theme] body.admin-layout-shell [data-comment], html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ticket-side] > .ds-card, html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-th i { animation: none !important; }
    }
</style>
