<x-admin-layout title="Getting started" heading="Getting started">
    @php
        $status = $readiness['status'];
        $badge = match ($status) {
            'ready' => ['success', 'Ready for production'],
            'complete' => ['info', 'Every required step is done'],
            'regressed' => ['danger', 'Was ready, now needs attention'],
            default => ['warning', 'Not ready for production yet'],
        };
        $heroTone = ['ready' => 'success', 'complete' => 'accent', 'regressed' => 'danger'][$status] ?? 'warning';
        $heroIcon = ['ready' => 'trophy', 'complete' => 'circle-check', 'regressed' => 'triangle-alert'][$status] ?? 'rocket';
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
        $stepState = fn (array $s): string => ($s['done'] || $s['managed']) ? 'done' : (($next && $next['key'] === $s['key']) ? 'current' : ($s['skipped'] ? 'skipped' : 'todo'));
        $phaseDone = fn (array $phase): int => count(array_filter($phase['steps'], fn ($s) => $s['done'] || $s['managed']));
    @endphp

    {{-- Modern view only: the setup journey (partials/modern-desk/getting-started); it hides the classic block below. --}}
    @include('partials.modern-desk.getting-started')

    <div class="space-y-5" data-gs-classic>
    <x-ui.page-header title="Getting started" description="Set up DMS step by step" icon="list-checks" />

    {{-- 1. Where you are: state, the numbers, what is still missing, and the production confirmation. --}}
    <x-ui.hero :tone="$heroTone" :icon="$heroIcon" eyebrow="Setup progress" :title="$badge[1]" data-getting-started-status="{{ $status }}">
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-sm text-slate-600" data-readiness-badge="{{ $badge[0] }}"><span>{{ $summary['required_done'] }} of {{ $summary['required_total'] }} required steps done</span> &middot; <span>{{ $summary['optional_done'] }} of {{ $summary['optional_total'] }} optional steps set up</span></span>
        </div>
        <x-ui.progress class="mt-3" :value="$summary['percent']" label="Required steps done" :tone="$status === 'ready' ? 'success' : null" />

        @if ($readiness['missing'] !== [])
            <p class="mt-4 text-sm font-semibold text-slate-800">Still needed for production:</p>
            <ul class="mt-2 flex flex-wrap gap-2" data-readiness-missing>
                @foreach ($readiness['missing'] as $missing)
                    <li><a class="ds-chip" data-tone="warning" href="#step-{{ $missing['key'] }}"><x-icon name="arrow-right" :size="14" /><span>{{ $missing['title'] }}</span>@if ($missing['skipped'])<span class="opacity-75">(skipped)</span>@endif</a></li>
                @endforeach
            </ul>
        @endif

        <div class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3" data-production-ready>
            @if ($canManage)
                <form method="POST" action="{{ route('admin.getting-started.production') }}" class="flex items-start gap-3" id="gs-ready-form">
                    @csrf
                    <input type="hidden" name="ready" value="0">
                    <input id="gs-ready" class="mt-1 h-5 w-5 shrink-0" type="checkbox" name="ready" value="1" @checked($readiness['confirmed'] !== null) @disabled($readiness['confirmed'] === null && $readiness['missing'] !== []) onchange="this.form.submit()">
                    <label for="gs-ready" class="min-w-0">
                        <span class="flex items-center gap-1.5 font-semibold text-slate-900"><x-icon name="shield-check" :size="16" /><span>This system is ready for production</span></span>
                        <span class="block text-sm text-slate-600">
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
                <p class="text-sm"><span class="font-semibold">Ready for production:</span> {{ $readiness['confirmed'] !== null ? 'yes' : 'not confirmed yet' }}. <span class="text-slate-600">An administrator who manages settings confirms it.</span></p>
            @endif
        </div>

        <x-slot:aside>
            <div class="flex items-center gap-5 lg:justify-end">
                <x-ui.progress ring :value="$summary['percent']" label="Required steps done" sub="Required" :size="120" :tone="$status === 'ready' ? 'success' : null" />
                <ul class="min-w-0 flex-1 space-y-2 text-sm lg:max-w-[15rem]" aria-label="Parts">
                    @foreach ($phases as $phaseIndex => $phase)
                        @php $pd = $phaseDone($phase); $pt = count($phase['steps']); @endphp
                        <li>
                            <a class="flex items-center justify-between gap-2 text-slate-700 hover:text-slate-900" href="#part-{{ $phase['key'] }}"><span class="flex min-w-0 items-center gap-1.5"><x-icon :name="$phase['icon']" :size="14" /><span class="truncate">{{ $phase['title'] }}</span></span><span class="shrink-0 text-xs text-slate-500" translate="no">{{ $pd }}/{{ $pt }}</span></a>
                            <x-ui.progress class="mt-1 !h-1.5" :value="$pd" :max="$pt" :tone="$pd === $pt ? 'success' : null" />
                        </li>
                    @endforeach
                </ul>
            </div>
        </x-slot:aside>
    </x-ui.hero>

    {{-- 2. What to do now --}}
    @if ($next)
        <x-ui.hero tone="accent" icon="target" eyebrow="Next step" data-next-step="{{ $next['key'] }}">
            <x-slot:aside>
                <div class="flex flex-wrap gap-2 lg:flex-col lg:items-stretch">
                    @if ($next['can_open'])
                        <x-ui.button variant="primary" icon="arrow-right" :href="$next['url']">{{ $next['action'] }}</x-ui.button>
                    @else
                        <p class="text-sm"><span>Ask an administrator who can open</span> <strong>{{ $next['page'] }}</strong>.</p>
                    @endif
                    <x-ui.button variant="secondary" icon="rotate-ccw" :href="route('admin.getting-started')">Check again</x-ui.button>
                    @if ($canManage)
                        <form method="POST" action="{{ route('admin.getting-started.skip', ['step' => $next['key']]) }}" class="lg:w-full">@csrf<x-ui.button type="submit" variant="ghost" icon="skip-forward" class="lg:w-full">Skip this step</x-ui.button></form>
                    @endif
                </div>
            </x-slot:aside>
            <p class="flex flex-wrap items-center gap-2 text-xl font-bold text-slate-900"><span class="inline-flex h-8 w-8 items-center justify-center rounded-full bg-sky-700 text-sm text-white" translate="no">{{ $numbers[$next['key']] }}</span><span>{{ $next['title'] }}</span>@if ($next['optional']) <x-ui.badge tone="neutral">Optional</x-ui.badge>@endif</p>
            <p class="mt-2 text-slate-700">{{ $next['why'] }}</p>
            <div class="mt-3 flex items-start gap-2 rounded-xl border border-sky-100 bg-sky-50/70 p-3 text-sm text-slate-800"><x-icon name="list-checks" :size="16" class="mt-0.5 text-sky-700" /><p><strong>How:</strong> {{ $next['how'] }}</p></div>
            <p class="mt-2 flex items-center gap-1.5 text-sm text-slate-600"><x-icon name="info" :size="14" /><span>Now:</span> <span>{{ $next['detail'] }}</span></p>
        </x-ui.hero>
    @else
        <x-ui.hero tone="success" icon="party-popper" eyebrow="Next step" title="Every step is done or skipped." text="Come back here any time: the list below always shows the real state, for example when a certificate expires or backups stop." data-next-step="none" />
    @endif

    {{-- 3. The whole path, one card per part --}}
    <div class="grid gap-5 2xl:grid-cols-2">
        @foreach ($phases as $phaseIndex => $phase)
            @php $pd = $phaseDone($phase); $pt = count($phase['steps']); @endphp
            <section class="ds-card scroll-mt-20" id="part-{{ $phase['key'] }}" data-phase="{{ $phase['key'] }}">
                <div class="ds-card__header">
                    <div class="flex min-w-0 items-center gap-3">
                        <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl {{ $pd === $pt ? 'bg-emerald-50 text-emerald-700' : 'bg-sky-50 text-sky-700' }}"><x-icon :name="$phase['icon']" :size="20" /></span>
                        <div class="min-w-0">
                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500"><span>Part {{ $phaseIndex + 1 }}</span></p>
                            <h2 class="text-base font-bold text-slate-900">{{ $phase['title'] }}</h2>
                        </div>
                    </div>
                    <div class="w-40 shrink-0">
                        <p class="text-right text-xs font-medium text-slate-600"><span>{{ $pd }} of {{ $pt }} done</span></p>
                        <x-ui.progress class="mt-1 !h-2" :value="$pd" :max="$pt" :tone="$pd === $pt ? 'success' : null" />
                    </div>
                </div>
                <div class="ds-card__body">
                    <ol class="ds-steps">
                        @foreach ($phase['steps'] as $s)
                            @php [$tone, $label] = $stepBadge($s); $st = $stepState($s); @endphp
                            <li class="ds-step scroll-mt-20" data-state="{{ $st }}" id="step-{{ $s['key'] }}" data-step="{{ $s['key'] }}" data-done="{{ $s['done'] ? 1 : 0 }}" data-skipped="{{ $s['skipped'] ? 1 : 0 }}" data-next="{{ $st === 'current' ? 1 : 0 }}">
                                <span class="ds-step__dot" aria-hidden="true">@if ($st === 'done')<x-icon name="check" :size="16" />@else<span translate="no">{{ $numbers[$s['key']] }}</span>@endif</span>
                                <div class="ds-step__body">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="ds-step__title">{{ $s['title'] }}</p>
                                        <x-ui.badge :tone="$tone">{{ $label }}</x-ui.badge>
                                        @if ($s['optional'])<x-ui.badge tone="neutral" icon="circle-dashed">Optional</x-ui.badge>@endif
                                    </div>
                                    <p class="mt-1 text-sm text-slate-700"><span>{{ $s['detail'] }}</span>@if ($s['value']) <span translate="no">{{ $s['value'] }}</span>@endif @if ($s['when'])<span>{{ $s['when'] }}</span>@endif</p>
                                    @unless ($s['done'] || $s['managed'])
                                        <p class="mt-1 text-sm text-slate-600">{{ $s['why'] }}</p>
                                        <p class="mt-1 text-sm text-slate-600"><strong>How:</strong> {{ $s['how'] }}</p>
                                    @endunless
                                    @unless ($s['managed'])
                                        <div class="mt-2 flex flex-wrap items-center gap-2">
                                            @if ($s['can_open'])
                                                <x-ui.button size="sm" :variant="$s['done'] ? 'ghost' : ($st === 'current' ? 'primary' : 'secondary')" icon="arrow-right" :href="$s['url']">{{ $s['action'] }}</x-ui.button>
                                            @else
                                                <span class="text-sm text-slate-600"><span>Ask an administrator who can open</span> <strong>{{ $s['page'] }}</strong>.</span>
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
                            </li>
                        @endforeach
                    </ol>
                </div>
            </section>
        @endforeach
    </div>

    {{-- 4. Leave and come back --}}
    <section class="ds-card flex flex-wrap items-center justify-between gap-4 p-5">
        <div class="flex min-w-0 items-start gap-3">
            <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-600"><x-icon name="eye" :size="20" /></span>
            <div class="min-w-0">
                <h2 class="font-bold text-slate-900">Skip setup for now</h2>
                <p class="text-sm text-slate-600">You can use DMS before every step is done. This page stays in the menu under Overview, and the list always shows the real state.</p>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($bannerHidden)
                <form method="POST" action="{{ route('admin.getting-started.banner') }}">@csrf<input type="hidden" name="hidden" value="0"><x-ui.button type="submit" variant="secondary" icon="eye">Show the setup banner on Overview again</x-ui.button></form>
            @else
                <form method="POST" action="{{ route('admin.getting-started.banner') }}">@csrf<input type="hidden" name="hidden" value="1"><input type="hidden" name="from" value="dashboard"><x-ui.button type="submit" variant="secondary">Skip setup for now and go to Overview</x-ui.button></form>
            @endif
            <x-ui.button variant="ghost" icon="circle-help" :href="route('admin.docs').'#setup-path'">Read the setup guide</x-ui.button>
        </div>
    </section>
    </div>
</x-admin-layout>
