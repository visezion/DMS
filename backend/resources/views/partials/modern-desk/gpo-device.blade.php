{{--
    Modern view, Group Policy on one PC: "The layer stack". The PC's report as four big numbers and, for the computer and the user part, a stack of
    layers: each applied GPO is a solid layer (enforced ones carry a mark, the link location is shown) and each GPO that did not apply is a dashed ghost
    layer with its reason. Collect report / Refresh Group Policy now keep their routes. Reads $device, $report, $container, $refusal, $pending,
    $canManage. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
@php
    $glReasons = ['security' => 'not allowed for this computer or user', 'wmi_filter' => 'WMI filter did not match', 'disabled_gpo' => 'this part of the GPO is off', 'disabled_link' => 'link turned off', 'inaccessible' => 'could not be read', 'empty' => 'no settings for this part'];
    $glSkips = ['not_requested' => 'not requested', 'no_domain_user' => 'no domain user was signed in', 'rsop_unavailable' => 'Windows had no Group Policy data for the signed-in user yet', 'failed' => 'could not be collected'];
    $glScopes = $report ? array_filter(['Computer' => $report->computer, 'User'.($report->user_account ? ' ('.$report->user_account.')' : '') => $report->user]) : [];
@endphp
<section class="mu-only gl-app gl-stack" data-mu-desk="gpo-device" aria-label="Group Policy on this PC">
    @if ($pending)<p class="gl-notice mu-lg" data-tone="warn">A {{ $pending->job_type === 'gpo_refresh' ? 'refresh' : 'report' }} is on its way to this PC ({{ $pending->created_at->diffForHumans() }}).</p>@endif
    @if ($refusal)<p class="gl-notice mu-lg" data-tone="warn" data-gl-refusal>{{ $refusal }}</p>@endif

    <div class="gl-stack__hero mu-lg gl-rise" style="--i: 1" data-gl-hero>
        <div class="gl-stack__who">
            <p class="gl-cap"><x-icon name="monitor" :size="14" /> <span>What this PC applied</span></p>
            <h2 translate="no">{{ $device->hostname }}</h2>
            @if ($container)<p class="gl-dim">Computer account in <code>{{ $container }}</code>.</p>@endif
            <div class="gl-stack__btns">
                @if ($canManage && $refusal === null)
                    <form method="POST" action="{{ route('admin.gpo.devices.report', $device->id) }}" class="gl-inline">@csrf<button type="submit" class="gl-btn" data-primary data-sm><x-icon name="download" :size="15" /><span>Collect report</span></button></form>
                    <form method="POST" action="{{ route('admin.gpo.devices.refresh', $device->id) }}" class="gl-inline">@csrf<button type="submit" class="gl-btn" data-sm><x-icon name="refresh-cw" :size="15" /><span>Refresh Group Policy now</span></button></form>
                @endif
                <a class="gl-btn" data-sm href="{{ route('admin.devices.show', $device->id) }}"><x-icon name="monitor" :size="15" /><span>Open the device page</span></a>
            </div>
        </div>
        @if ($report === null)
            <div class="gl-empty"><x-icon name="scroll-text" :size="26" /><strong>No Group Policy report from this PC yet.</strong></div>
        @else
            <dl class="gl-stack__nums">
                <div><dt>Report from</dt><dd translate="no">{{ $report->collected_at?->diffForHumans() ?? '-' }}</dd></div>
                <div><dt>Last Group Policy refresh</dt><dd translate="no">{{ $report->last_refresh_at?->format('Y-m-d H:i') ?? '-' }}</dd></div>
                <div><dt>Applied GPOs (computer)</dt><dd translate="no">{{ count($report->computer['applied'] ?? []) }}</dd></div>
                <div @if ($report->error_count > 0) data-tone="bad" @endif><dt>Errors</dt><dd translate="no">{{ $report->error_count }}</dd></div>
            </dl>
        @endif
    </div>

    @if ($report)
        @if (is_array($report->protection) && $report->protection !== [])<p class="gl-notice mu-lg" data-tone="warn">This PC is frozen: settings Group Policy changes on disk are undone at restart, but Windows applies Group Policy again at every start, so linked GPOs still apply.</p>@endif
        @if ($report->user === null && $report->user_skipped_reason)<p class="gl-dim" style="padding: 0 6px">User part: {{ $glSkips[$report->user_skipped_reason] ?? $report->user_skipped_reason }}.</p>@endif
        <div class="gl-stack__cols">
            @foreach ($glScopes as $label => $scope)
                <section class="gl-card mu-lg gl-rise" style="--i: {{ $loop->index + 2 }}" data-gl-scope>
                    <div class="gl-card__head"><h2>{{ $label }}</h2><span class="gl-pill gl-pill--plain"><span translate="no">{{ count($scope['applied'] ?? []) }}</span>&nbsp;<span>Applied</span></span></div>
                    <ol class="gl-layers">
                        @forelse ($scope['applied'] ?? [] as $g)
                            <li class="gl-layer" data-gpo-applied="{{ $g['guid'] }}" style="--k: {{ $loop->index }}">
                                <span class="gl-layer__n" translate="no">{{ $loop->iteration }}</span>
                                <span class="gl-layer__main">
                                    @if ($g['guid'])<a href="{{ route('admin.gpo.show', trim($g['guid'], '{}')) }}">{{ $g['name'] }}</a>@else<strong>{{ $g['name'] }}</strong>@endif
                                    <small>{{ $g['link_som'] }}</small>
                                </span>
                                @if (! empty($g['enforced']))<span class="gl-pill gl-pill--plain">Enforced</span>@endif
                                <span class="gl-pill" data-tone="ok">Applied</span>
                            </li>
                        @empty
                            <li class="gl-empty">No GPO applied.</li>
                        @endforelse
                        @foreach ($scope['denied'] ?? [] as $g)
                            <li class="gl-layer gl-layer--ghost" data-gpo-denied="{{ $g['guid'] }}">
                                <span class="gl-layer__n" aria-hidden="true">-</span>
                                <span class="gl-layer__main"><strong>{{ $g['name'] }}</strong><small>({{ $glReasons[$g['reason']] ?? $g['reason'] }})</small></span>
                                <span class="gl-pill" data-tone="warn">Not applied</span>
                            </li>
                        @endforeach
                    </ol>
                    @if (! empty($scope['errors']))<ul class="gl-errs">@foreach ($scope['errors'] as $e)<li>{{ $e }}</li>@endforeach</ul>@endif
                </section>
            @endforeach
        </div>
        @if (is_array($report->refresh))<p class="gl-dim" style="padding: 0 6px">Last refresh from DMS: exit code {{ $report->refresh['exit_code'] ?? '-' }}@if (! empty($report->refresh['timed_out'])), timed out @endif.</p>@endif
    @endif
</section>

<style>
    html[data-ui="modern"] .gl-stack .gl-stack__hero { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.5fr); gap: 20px 36px; padding: 28px 32px; border-radius: var(--lg-r-xl); align-items: center; }
    html[data-ui="modern"] .gl-stack .gl-stack__who { display: grid; gap: 10px; justify-items: start; min-width: 0; }
    html[data-ui="modern"] .gl-stack .gl-stack__who h2 { font-size: clamp(1.7rem, 3vw, 2.5rem); font-weight: 700; letter-spacing: -.04em; line-height: 1.05; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-stack .gl-dim { color: var(--lg-text-3); font-size: 13px; }
    html[data-ui="modern"] .gl-stack .gl-stack__btns { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 4px; }
    html[data-ui="modern"] .gl-stack .gl-inline { display: inline-flex; margin: 0; }
    html[data-ui="modern"] .gl-stack .gl-stack__nums { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin: 0; }
    html[data-ui="modern"] .gl-stack .gl-stack__nums > div { display: grid; gap: 2px; padding: 14px 16px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .gl-stack .gl-stack__nums dt { font-size: 11px; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-stack .gl-stack__nums dd { font-size: 1.5rem; font-weight: 300; letter-spacing: -.03em; color: #fff; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-stack .gl-stack__nums > div[data-tone="bad"] dd { color: var(--lg-bad); }
    html[data-ui="modern"] .gl-stack .gl-stack__cols { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; align-items: start; }
    html[data-ui="modern"] .gl-stack .gl-layers { display: grid; gap: 8px; margin-top: 4px; }
    html[data-ui="modern"] .gl-stack .gl-layer { display: flex; align-items: center; gap: 12px; padding: 12px 14px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .09); border: 1px solid rgba(255, 255, 255, .16); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .22); animation: gl-layer .6s var(--lg-spring) backwards; animation-delay: calc(.35s + var(--k, 0) * 80ms); min-width: 0; }
    @keyframes gl-layer { from { opacity: 0; transform: translateY(-14px) scale(.96); } }
    html[data-ui="modern"] .gl-stack .gl-layer__n { display: grid; place-items: center; flex: none; width: 28px; height: 28px; border-radius: 50%; background: #f4f4f5; color: #0b0b0f; font-size: 12.5px; font-weight: 700; }
    html[data-ui="modern"] .gl-stack .gl-layer__main { flex: 1; min-width: 0; display: grid; gap: 1px; }
    html[data-ui="modern"] .gl-stack .gl-layer__main :is(a, strong) { color: #fff; font-weight: 600; font-size: 14.5px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-stack .gl-layer__main a:hover { text-decoration: underline; }
    html[data-ui="modern"] .gl-stack .gl-layer__main small { font-size: 12px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-stack .gl-layer--ghost { background: transparent; border: 1px dashed rgba(255, 255, 255, .3); box-shadow: none; }
    html[data-ui="modern"] .gl-stack .gl-layer--ghost .gl-layer__n { background: transparent; border: 1px dashed rgba(255, 255, 255, .45); color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-stack .gl-errs { display: grid; gap: 4px; margin-top: 10px; font-size: 12.5px; color: var(--lg-bad); }
    @media (max-width: 900px) {
        html[data-ui="modern"] .gl-stack .gl-stack__hero, html[data-ui="modern"] .gl-stack .gl-stack__cols { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .gl-stack .gl-stack__hero { padding: 22px; }
    }
    @media (max-width: 520px) {
        html[data-ui="modern"] .gl-stack .gl-layer { flex-wrap: wrap; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .gl-stack .gl-layer { animation: none !important; }
    }
</style>
