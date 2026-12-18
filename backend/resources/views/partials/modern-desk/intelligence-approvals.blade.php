{{--
    Modern view, Approval Center: "The decision deck". Every waiting request is a card in a deck with a ring that fills as its time runs out (the ring turns amber
    when it has waited more than 30 minutes) and two capsule buttons, Approve and Reject. Requests that are already decided sit below as a quiet inset list.
    Included by admin/endpoint-intelligence/approvals.blade.php, so it reads that view's $approvals. Approve and Reject call the same approvalPost() function
    (same routes, same CSRF token, same reject note) as the classic table; requests with their own decision flow keep the same pointer to that flow.
    Shown only in the modern view (.mu-only); the classic card stays in the page, hidden there (data-ei-classic).
--}}
@php
    $apGuard = \App\Services\Protection\ProtectionApprovalGuard::class;
    $apDecidedIn = static fn ($a) => $apGuard::OWN_FLOWS[$a->request_type] ?? (in_array($a->request_type, $apGuard::REQUEST_TYPES, true) ? 'Workstation Protection' : null);
    $apPending = $approvals->where('status', 'pending')->values();
    $apSettled = $approvals->where('status', '!=', 'pending')->values();
    $apRing = static function ($a): ?float {
        if (! $a->created_at || ! $a->expires_at) {
            return null;
        }
        $total = max(1, $a->expires_at->getTimestamp() - $a->created_at->getTimestamp());

        return max(0.0, min(1.0, (now()->getTimestamp() - $a->created_at->getTimestamp()) / $total));
    };
    $apTone = static fn ($v): string => match (strtolower((string) $v)) {
        'approved', 'success', 'completed' => 'ok', 'rejected', 'failed', 'expired', 'critical', 'high' => 'bad', 'pending', 'medium' => 'warn', default => 'neutral',
    };
@endphp

<section class="mu-only mu-ei-ap" data-ei-approvals aria-label="Approval requests">
    @if ($approvals->isEmpty())
        <div class="mu-ei-ap__clear mu-lg">
            <svg viewBox="0 0 64 64" width="72" height="72" aria-hidden="true"><circle cx="32" cy="32" r="28" fill="none" stroke="currentColor" stroke-opacity=".25" stroke-width="3"/><path class="mu-ei-ap__tick" d="M20 33l8 8 17-18" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/></svg>
            <h3>No approval requests yet.</h3>
            <p>Requests appear here when a response action needs a person to decide.</p>
            <a class="mu-ei__cap" href="{{ route('admin.intelligence.remediation') }}"><x-icon name="wrench" :size="15" /><span>Open Remediation</span></a>
        </div>
    @else
        <div class="mu-ei-ap__head">
            <h3>Waiting for your decision</h3>
            <span class="mu-ei-ap__count" data-ei-ap-count>{{ $apPending->count() }}</span>
        </div>
        @if ($apPending->isEmpty())
            <div class="mu-ei-ap__clear mu-lg mu-ei-ap__clear--small">
                <x-icon name="circle-check" :size="22" /><span>Nothing is waiting. Every request has been decided.</span>
            </div>
        @else
            <div class="mu-ei-ap__deck">
                @foreach ($apPending as $i => $approval)
                    @php
                        $elsewhere = $apDecidedIn($approval);
                        $ring = $apRing($approval);
                        $late = $approval->created_at && $approval->created_at->lte(now()->subMinutes(30));
                        $circ = 2 * M_PI * 22;
                    @endphp
                    <article class="mu-ei-ap__card mu-lg" style="--i: {{ $i }}" data-ei-ap-card="{{ $approval->id }}" @if ($late) data-late @endif>
                        <div class="mu-ei-ap__top">
                            <svg class="mu-ei-ap__ring" viewBox="0 0 52 52" width="52" height="52" aria-hidden="true">
                                <circle cx="26" cy="26" r="22" fill="none" stroke="currentColor" stroke-opacity=".16" stroke-width="4"/>
                                @if ($ring !== null)
                                    <circle class="mu-ei-ap__arc" cx="26" cy="26" r="22" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-dasharray="{{ round($circ, 1) }}" stroke-dashoffset="{{ round($circ * (1 - $ring), 1) }}" transform="rotate(-90 26 26)" style="--ei-full: {{ round($circ, 1) }}; --ei-off: {{ round($circ * (1 - $ring), 1) }}"/>
                                @endif
                                <circle class="mu-ei-ap__dot" cx="26" cy="26" r="4" fill="currentColor"/>
                            </svg>
                            <div class="mu-ei-ap__who">
                                <h4>{{ ucfirst(str_replace('_', ' ', (string) $approval->request_type)) }}</h4>
                                <p>
                                    <x-intelligence.level :value="$approval->risk_level" />
                                    <span class="mu-ei-ap__exp">{{ $approval->expires_at ? $approval->expires_at->diffForHumans() : 'none' }}</span>
                                </p>
                            </div>
                        </div>
                        @if ($approval->reason)
                            <p class="mu-ei-ap__reason">{{ \Illuminate\Support\Str::limit((string) $approval->reason, 180) }}</p>
                        @endif
                        <div class="mu-ei-ap__act">
                            @if ($elsewhere !== null)
                                @if ($approval->request_type === 'change_request' && $approval->request_ref_id)
                                    <a class="mu-ei-ap__btn" href="{{ route('admin.helpdesk.show', $approval->request_ref_id) }}"><x-icon name="arrow-up-right" :size="15" /><span>Decide on the change ticket</span></a>
                                @else
                                    <span class="mu-ei-ap__else"><span>Decided in:</span> <span>{{ $elsewhere }}</span></span>
                                @endif
                            @else
                                <button type="button" class="mu-ei-ap__btn mu-ei-ap__btn--ok" onclick="approvalPost('{{ route('admin.intelligence.approvals.approve', $approval->id) }}')"><x-icon name="check" :size="16" /><span>Approve</span></button>
                                <button type="button" class="mu-ei-ap__btn mu-ei-ap__btn--no" onclick="approvalPost('{{ route('admin.intelligence.approvals.reject', $approval->id) }}', { note: 'Rejected from approval center.' })"><x-icon name="x" :size="16" /><span>Reject</span></button>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @endif

        @if ($apSettled->isNotEmpty())
            <div class="mu-ei-ap__head mu-ei-ap__head--sub"><h3>Decided</h3></div>
            <ul class="mu-ei-ap__list mu-lg">
                @foreach ($apSettled as $approval)
                    <li data-tone="{{ $apTone($approval->status) }}">
                        <span class="mu-ei-ap__mark" aria-hidden="true"></span>
                        <span class="mu-ei-ap__li-main">
                            <b>{{ ucfirst(str_replace('_', ' ', (string) $approval->request_type)) }}</b>
                            @if ($approval->reason)<small>{{ \Illuminate\Support\Str::limit((string) $approval->reason, 120) }}</small>@endif
                        </span>
                        <x-intelligence.level :value="$approval->risk_level" />
                        <x-intelligence.level :value="$approval->status" />
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
    <p class="mu-ei-ap__out" data-approval-output role="status" aria-live="polite"></p>
</section>

<style>
    html[data-ui="modern"] .mu-only.mu-ei-ap { display: grid; gap: 14px; font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-ei-ap__head { display: flex; align-items: center; gap: 10px; margin-top: 4px; }
    html[data-ui="modern"] .mu-ei-ap__head h3 { margin: 0; font-size: 1.35rem; font-weight: 700; letter-spacing: -.03em; color: var(--lg-text); }
    html[data-ui="modern"] .mu-ei-ap__head--sub h3 { font-size: 1.05rem; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-ei-ap__count { min-width: 28px; padding: 2px 10px; border-radius: 999px; text-align: center; font-weight: 700; font-size: .85rem; background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-ei-ap__deck { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 16px; }
    html[data-ui="modern"] .mu-ei-ap__card { display: grid; gap: 14px; padding: 20px; border-radius: var(--lg-r-xl); animation: mu-ei-ap-deal .7s var(--lg-spring) calc(var(--i) * 70ms + 150ms) backwards; transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-ei-ap__card:hover { transform: translateY(-3px); }
    @keyframes mu-ei-ap-deal { from { opacity: 0; transform: translateY(26px) scale(.96) rotate(-1deg); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-ei-ap__top { display: flex; align-items: center; gap: 14px; }
    html[data-ui="modern"] .mu-ei-ap__ring { flex: none; color: var(--lg-text); }
    html[data-ui="modern"] .mu-ei-ap__card[data-late] .mu-ei-ap__ring { color: var(--lg-warn); }
    html[data-ui="modern"] .mu-ei-ap__arc { animation: mu-ei-ap-fill 1.2s var(--lg-spring) .3s both; }
    @keyframes mu-ei-ap-fill { from { stroke-dashoffset: var(--ei-full); } to { stroke-dashoffset: var(--ei-off); } }
    html[data-ui="modern"] .mu-ei-ap__dot { animation: mu-ei-pulse 2.2s ease-in-out infinite; transform-origin: center; }
    html[data-ui="modern"] .mu-ei-ap__who { min-width: 0; }
    html[data-ui="modern"] .mu-ei-ap__who h4 { margin: 0 0 6px; font-size: 1.12rem; font-weight: 700; letter-spacing: -.025em; color: var(--lg-text); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-ei-ap__who p { margin: 0; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    html[data-ui="modern"] .mu-ei-ap__exp { font-size: .78rem; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-ei-ap__reason { margin: 0; font-size: .9rem; line-height: 1.5; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-ei-ap__act { display: flex; flex-wrap: wrap; gap: 10px; }
    html[data-ui="modern"] .mu-ei-ap__btn { flex: 1 1 120px; display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 11px 18px; border-radius: 999px; font: 600 .9rem var(--lg-font); cursor: pointer; text-decoration: none;
        color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge); transition: transform .2s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .mu-ei-ap__btn:hover { background: rgba(255, 255, 255, .24); }
    html[data-ui="modern"] .mu-ei-ap__btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-ei-ap__btn:focus-visible { outline: 2px solid #f5f5f7; outline-offset: 2px; }
    html[data-ui="modern"] .mu-ei-ap__btn--ok { background: var(--lg-control-on); color: var(--lg-on-light); border-color: transparent; }
    html[data-ui="modern"] .mu-ei-ap__btn--ok:hover { background: #fff; }
    html[data-ui="modern"] .mu-ei-ap__btn--no { color: var(--lg-bad); }
    html[data-ui="modern"] .mu-ei-ap__else { font-size: .84rem; color: var(--lg-text-3); padding: 8px 2px; }
    html[data-ui="modern"] .mu-ei-ap__list { list-style: none; margin: 0; padding: 4px 0; border-radius: var(--lg-r-lg); }
    html[data-ui="modern"] .mu-ei-ap__list li { display: flex; align-items: center; gap: 12px; padding: 12px 18px 12px 20px; position: relative; }
    html[data-ui="modern"] .mu-ei-ap__list li + li::before { content: ""; position: absolute; top: 0; left: 44px; right: 0; height: 1px; background: var(--lg-sep); }
    html[data-ui="modern"] .mu-ei-ap__mark { flex: none; width: 10px; height: 10px; border-radius: 50%; background: var(--lg-text-3); }
    html[data-ui="modern"] .mu-ei-ap__list li[data-tone="ok"] .mu-ei-ap__mark { background: var(--lg-ok); }
    html[data-ui="modern"] .mu-ei-ap__list li[data-tone="bad"] .mu-ei-ap__mark { background: var(--lg-bad); }
    html[data-ui="modern"] .mu-ei-ap__list li[data-tone="warn"] .mu-ei-ap__mark { background: var(--lg-warn); }
    html[data-ui="modern"] .mu-ei-ap__li-main { flex: 1; min-width: 0; display: grid; }
    html[data-ui="modern"] .mu-ei-ap__li-main b { font-weight: 600; color: var(--lg-text); }
    html[data-ui="modern"] .mu-ei-ap__li-main small { color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-ei-ap__clear { display: grid; justify-items: center; gap: 8px; padding: 36px 20px; border-radius: var(--lg-r-xl); text-align: center; color: var(--lg-text); }
    html[data-ui="modern"] .mu-ei-ap__clear h3 { margin: 6px 0 0; font-size: 1.3rem; font-weight: 700; letter-spacing: -.03em; }
    html[data-ui="modern"] .mu-ei-ap__clear p { margin: 0 0 8px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-ei-ap__clear--small { grid-auto-flow: column; justify-content: center; padding: 18px; }
    html[data-ui="modern"] .mu-ei-ap__tick { stroke-dasharray: 60; stroke-dashoffset: 60; animation: mu-ei-ap-draw .9s var(--lg-spring) .3s forwards; }
    @keyframes mu-ei-ap-draw { to { stroke-dashoffset: 0; } }
    html[data-ui="modern"] .mu-ei-ap__out { display: none; margin: 0; padding: 12px 18px; border-radius: var(--lg-r-md); font-size: .9rem; background: var(--lg-control); border: 1px solid var(--lg-border); color: var(--lg-text); }
    html[data-ui="modern"] .mu-ei-ap__out[data-state] { display: block; }
    html[data-ui="modern"] .mu-ei-ap__out[data-state="ok"] { border-color: var(--lg-ok); }
    html[data-ui="modern"] .mu-ei-ap__out[data-state="bad"] { border-color: var(--lg-bad); }
    @media (max-width: 520px) { html[data-ui="modern"] .mu-ei-ap__deck { grid-template-columns: minmax(0, 1fr); } }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-ei-ap__card, html[data-ui="modern"] .mu-ei-ap__arc, html[data-ui="modern"] .mu-ei-ap__dot, html[data-ui="modern"] .mu-ei-ap__tick { animation: none !important; }
        html[data-ui="modern"] .mu-ei-ap__tick { stroke-dashoffset: 0; }
        html[data-ui="modern"] .mu-ei-ap__card, html[data-ui="modern"] .mu-ei-ap__btn { transition: none; }
    }
</style>
