<x-admin-layout title="Getting started" heading="Getting started">
    @php
        $status = $readiness['status'];
        $badge = match ($status) {
            'ready' => ['success', 'Ready for production'],
            'complete' => ['info', 'Every required step is done'],
            'regressed' => ['danger', 'Was ready, now needs attention'],
            default => ['warning', 'Not ready for production yet'],
        };
        $next = $summary['next'];
        $stepBadge = function (array $s): array {
            if ($s['managed']) {
                return ['neutral', 'Done by the server operator'];
            }
            if ($s['done']) {
                return ['success', 'Done'];
            }
            if ($s['skipped']) {
                return ['neutral', 'Skipped'];
            }

            return $s['optional'] ? ['neutral', 'Not set up'] : ['warning', 'To do'];
        };
    @endphp

    <style>
        .gs-progress { height: .6rem; border-radius: 999px; background: var(--ds-border, #e2e8f0); overflow: hidden; }
        .gs-progress > span { display: block; height: 100%; background: #10b981; }
        .gs-step { display: grid; grid-template-columns: 2.25rem 1fr; gap: .75rem; padding: .9rem 0; border-top: 1px solid var(--ds-border, #e2e8f0); }
        .gs-step:first-child { border-top: 0; }
        .gs-num { width: 2rem; height: 2rem; border-radius: 999px; display: grid; place-items: center; font-weight: 700; font-size: .85rem; background: #f1f5f9; color: #334155; }
        .gs-step[data-done="1"] .gs-num { background: #d1fae5; color: #065f46; }
        .gs-step[data-next="1"] { background: #f0f9ff; border-radius: .75rem; padding-left: .5rem; padding-right: .5rem; }
        .gs-step[data-next="1"] .gs-num { background: #0284c7; color: #fff; }
        .gs-next { border: 2px solid #0ea5e9; }
        .gs-muted { color: #64748b; }
        .gs-ready-box { display: flex; align-items: flex-start; gap: .6rem; padding: .75rem; border-radius: .75rem; border: 1px solid var(--ds-border, #e2e8f0); }
        .gs-ready-box input { width: 1.15rem; height: 1.15rem; margin-top: .15rem; }
        .gs-phase-title { display: flex; align-items: center; gap: .5rem; }
    </style>

    <x-ui.page-header title="Getting started" description="Set up DMS step by step" icon="list-checks" />

    {{-- 1. Where you are --}}
    <x-ui.card title="Setup progress" icon="clipboard-list" data-getting-started-status="{{ $status }}">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <x-ui.badge :tone="$badge[0]" data-readiness-badge>{{ $badge[1] }}</x-ui.badge>
            <p class="text-sm gs-muted"><span>{{ $summary['required_done'] }} of {{ $summary['required_total'] }} required steps done</span> · <span>{{ $summary['optional_done'] }} of {{ $summary['optional_total'] }} optional steps set up</span></p>
        </div>
        <div class="gs-progress mt-3" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $summary['percent'] }}" aria-label="Required steps done"><span style="width: {{ $summary['percent'] }}%"></span></div>

        @if ($readiness['missing'] !== [])
            <p class="mt-3 text-sm"><strong>Still needed for production:</strong></p>
            <ul class="mt-1 list-disc pl-5 text-sm" data-readiness-missing>
                @foreach ($readiness['missing'] as $missing)
                    <li><a class="underline" href="#step-{{ $missing['key'] }}">{{ $missing['title'] }}</a>@if ($missing['skipped']) <span class="gs-muted">(skipped)</span>@endif</li>
                @endforeach
            </ul>
        @endif

        <div class="gs-ready-box mt-4" data-production-ready>
            @if ($canManage)
                <form method="POST" action="{{ route('admin.getting-started.production') }}" class="flex items-start gap-2" id="gs-ready-form">
                    @csrf
                    <input type="hidden" name="ready" value="0">
                    <input id="gs-ready" type="checkbox" name="ready" value="1" @checked($readiness['confirmed'] !== null) @disabled($readiness['confirmed'] === null && $readiness['missing'] !== []) onchange="this.form.submit()">
                    <label for="gs-ready">
                        <span class="font-semibold">This system is ready for production</span>
                        <span class="block text-sm gs-muted">
                            @if ($readiness['confirmed'] === null && $readiness['missing'] !== [])
                                You can tick this when every required step is done.
                            @elseif ($readiness['confirmed'] === null)
                                Every required step is done. Tick this to confirm that you checked the setup and it is ready.
                            @else
                                <span>Confirmed by</span> <span translate="no">{{ $readiness['confirmed']['by'] }}, {{ \Illuminate\Support\Carbon::parse($readiness['confirmed']['at'])->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</span>
                                @if ($status === 'regressed') <span class="font-semibold text-red-700">A required step is no longer done. Fix it, or untick this box.</span>@endif
                            @endif
                        </span>
                    </label>
                    <noscript><button type="submit" class="ds-btn ds-btn--secondary ds-btn--sm">Save</button></noscript>
                </form>
            @else
                <p class="text-sm"><span class="font-semibold">Ready for production:</span> {{ $readiness['confirmed'] !== null ? 'yes' : 'not confirmed yet' }}. <span class="gs-muted">An administrator who manages settings confirms it.</span></p>
            @endif
        </div>
    </x-ui.card>

    {{-- 2. What to do now --}}
    @if ($next)
        <x-ui.card class="gs-next mt-4" title="Next step" icon="arrow-right" data-next-step="{{ $next['key'] }}">
            <p class="text-lg font-semibold"><span>Step {{ $numbers[$next['key']] }}</span>: <span>{{ $next['title'] }}</span>@if ($next['optional']) <x-ui.badge tone="neutral">Optional</x-ui.badge>@endif</p>
            <p class="mt-2">{{ $next['why'] }}</p>
            <p class="mt-2 text-sm"><strong>How:</strong> {{ $next['how'] }}</p>
            <p class="mt-2 text-sm gs-muted"><span>Now:</span> <span>{{ $next['detail'] }}</span></p>
            <div class="mt-4 flex flex-wrap gap-2">
                @if ($next['can_open'])
                    <x-ui.button variant="primary" icon="arrow-right" :href="$next['url']">{{ $next['action'] }}</x-ui.button>
                @else
                    <p class="text-sm"><span>Ask an administrator who can open</span> <strong>{{ $next['page'] }}</strong>.</p>
                @endif
                <x-ui.button variant="secondary" icon="rotate-ccw" :href="route('admin.getting-started')">Check again</x-ui.button>
                @if ($canManage)
                    <form method="POST" action="{{ route('admin.getting-started.skip', ['step' => $next['key']]) }}">@csrf<x-ui.button type="submit" variant="ghost">Skip this step</x-ui.button></form>
                @endif
            </div>
        </x-ui.card>
    @else
        <x-ui.alert tone="success" class="mt-4" data-next-step="none">
            <p class="font-semibold">Every step is done or skipped.</p>
            <p class="mt-1">Come back here any time: the list below always shows the real state, for example when a certificate expires or backups stop.</p>
        </x-ui.alert>
    @endif

    {{-- 3. The whole path --}}
    @foreach ($phases as $phaseIndex => $phase)
        <x-ui.card class="mt-4" data-phase="{{ $phase['key'] }}">
            <h2 class="gs-phase-title text-base font-semibold"><x-icon :name="$phase['icon']" :size="18" /><span><span>Part {{ $phaseIndex + 1 }}</span>: <span>{{ $phase['title'] }}</span></span></h2>
            <div class="mt-2">
                @foreach ($phase['steps'] as $s)
                    @php [$tone, $label] = $stepBadge($s); @endphp
                    <div class="gs-step" id="step-{{ $s['key'] }}" data-step="{{ $s['key'] }}" data-done="{{ $s['done'] ? 1 : 0 }}" data-skipped="{{ $s['skipped'] ? 1 : 0 }}" data-next="{{ $next && $next['key'] === $s['key'] ? 1 : 0 }}">
                        <div class="gs-num" aria-hidden="true">{{ $s['done'] ? '✓' : $numbers[$s['key']] }}</div>
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <p class="font-semibold">{{ $s['title'] }}</p>
                                <x-ui.badge :tone="$tone">{{ $label }}</x-ui.badge>
                                @if ($s['optional'])<x-ui.badge tone="neutral" icon="circle-dashed">Optional</x-ui.badge>@endif
                            </div>
                            <p class="mt-1 text-sm"><span>{{ $s['detail'] }}</span>@if ($s['value']) <span translate="no">{{ $s['value'] }}</span>@endif @if ($s['when'])<span>{{ $s['when'] }}</span>@endif</p>
                            @unless ($s['done'] || $s['managed'])
                                <p class="mt-1 text-sm gs-muted">{{ $s['why'] }}</p>
                                <p class="mt-1 text-sm gs-muted"><strong>How:</strong> {{ $s['how'] }}</p>
                            @endunless
                            @unless ($s['managed'])
                                <div class="mt-2 flex flex-wrap items-center gap-2">
                                    @if ($s['can_open'])
                                        <x-ui.button size="sm" :variant="$s['done'] ? 'ghost' : 'secondary'" icon="arrow-right" :href="$s['url']">{{ $s['action'] }}</x-ui.button>
                                    @else
                                        <span class="text-sm gs-muted"><span>Ask an administrator who can open</span> <strong>{{ $s['page'] }}</strong>.</span>
                                    @endif
                                    @if ($canManage && ! $s['done'])
                                        @if ($s['skipped'])
                                            <form method="POST" action="{{ route('admin.getting-started.unskip', ['step' => $s['key']]) }}">@csrf<x-ui.button size="sm" type="submit" variant="ghost" icon="rotate-ccw">Undo skip</x-ui.button></form>
                                        @else
                                            <form method="POST" action="{{ route('admin.getting-started.skip', ['step' => $s['key']]) }}">@csrf<x-ui.button size="sm" type="submit" variant="ghost">Skip</x-ui.button></form>
                                        @endif
                                    @endif
                                </div>
                            @endunless
                        </div>
                    </div>
                @endforeach
            </div>
        </x-ui.card>
    @endforeach

    {{-- 4. Leave and come back --}}
    <x-ui.card class="mt-4" title="Skip setup for now" icon="eye">
        <p class="text-sm">You can use DMS before every step is done. This page stays in the menu under Overview, and the list always shows the real state.</p>
        <div class="mt-3 flex flex-wrap gap-2">
            @if ($bannerHidden)
                <form method="POST" action="{{ route('admin.getting-started.banner') }}">@csrf<input type="hidden" name="hidden" value="0"><x-ui.button type="submit" variant="secondary" icon="eye">Show the setup banner on Overview again</x-ui.button></form>
            @else
                <form method="POST" action="{{ route('admin.getting-started.banner') }}">@csrf<input type="hidden" name="hidden" value="1"><input type="hidden" name="from" value="dashboard"><x-ui.button type="submit" variant="secondary">Skip setup for now and go to Overview</x-ui.button></form>
            @endif
            <x-ui.button variant="ghost" icon="circle-help" :href="route('admin.docs').'#setup-path'">Read the setup guide</x-ui.button>
        </div>
    </x-ui.card>
</x-admin-layout>
