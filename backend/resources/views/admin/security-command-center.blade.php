<x-admin-layout title="Security Hardening" heading="Security Hardening">
    @php
        $toneMap = [
            'good' => ['label' => 'Good', 'tone' => 'success', 'icon' => 'circle-check'],
            'warning' => ['label' => 'Needs Action', 'tone' => 'warning', 'icon' => 'triangle-alert'],
            'info' => ['label' => 'Info', 'tone' => 'info', 'icon' => 'info'],
        ];
        $priorityMap = [
            'critical' => ['label' => 'Critical', 'tone' => 'danger', 'icon' => 'siren'],
            'high' => ['label' => 'High', 'tone' => 'warning', 'icon' => 'triangle-alert'],
            'medium' => ['label' => 'Medium', 'tone' => 'info', 'icon' => 'info'],
            'low' => ['label' => 'Low', 'tone' => 'neutral', 'icon' => 'circle-dashed'],
        ];

        $score = (int) ($summary['score'] ?? 0);
        $scoreSafe = max(0, min(100, $score));

        $controlsCollection = collect($controls ?? []);
        $criticalWarnings = $controlsCollection->filter(fn ($c) => ($c['status'] ?? '') === 'warning' && strtolower((string) ($c['priority'] ?? '')) === 'critical')->count();
        $highWarnings = $controlsCollection->filter(fn ($c) => ($c['status'] ?? '') === 'warning' && strtolower((string) ($c['priority'] ?? '')) === 'high')->count();

        if ($criticalWarnings > 0) {
            $heroTone = 'danger';
            $heroTitle = 'Critical controls need action';
        } elseif (($summary['warning'] ?? 0) > 0) {
            $heroTone = 'warning';
            $heroTitle = 'Some controls need action';
        } else {
            $heroTone = 'success';
            $heroTitle = 'All checks are good';
        }
        $progressTone = $heroTone === 'danger' ? 'danger' : ($heroTone === 'warning' ? 'warning' : 'success');

        // Controls that need action come first; the order inside each group is kept.
        $rank = ['warning' => 0, 'info' => 1, 'good' => 2];
        $ordered = $controlsCollection->values()->map(fn ($c, $i) => [$rank[strtolower((string) ($c['status'] ?? 'info'))] ?? 1, $i, $c])->sort(fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]])->map(fn ($row) => $row[2])->values();
    @endphp

    <div class="security-hardening-shell min-w-0 max-w-full space-y-5 overflow-x-clip">
    <x-ui.page-header title="Security hardening" description="Read-only security checks" help="A read-only view of runtime controls, environment flags and job health. These checks report status; they do not change settings." icon="shield-check">
        <x-ui.button variant="secondary" icon="settings" :href="route('admin.settings')">Open Security Settings</x-ui.button>
    </x-ui.page-header>

    <x-ui.hero :tone="$heroTone" icon="shield-check" eyebrow="Hardening Radar" :title="$heroTitle" text="Live risk view generated from runtime controls, environment flags, and current job health.">
        <x-ui.progress :value="$scoreSafe" :tone="$progressTone" label="Security Score" />
        <div class="mt-3 flex flex-wrap items-center gap-2 text-sm">
            <span class="ds-chip">Checked: {{ $summary['checked_at'] }}</span>
            <span class="ds-chip">Warning pressure: {{ app()->getLocale() === 'tr' ? str_replace('.', ',', (string) $summary['warning_pressure']) : $summary['warning_pressure'] }}%</span>
            <span class="ds-chip">Target: keep warnings under 10%</span>
        </div>
    </x-ui.hero>

    <section class="ds-stats">
        <x-ui.stat label="Security Score" :value="app()->getLocale() === 'tr' ? '%'.$scoreSafe : $scoreSafe.'%'" :hint="'Checked: '.$summary['checked_at']" icon="shield-check" :tone="$progressTone === 'success' ? 'success' : $progressTone" />
        <x-ui.stat label="Good" :value="$summary['good']" icon="circle-check" tone="success" />
        <x-ui.stat label="Needs Action" :value="$summary['warning']" icon="triangle-alert" :tone="$summary['warning'] > 0 ? 'warning' : null" />
        <x-ui.stat label="Info" :value="$summary['info']" icon="info" />
    </section>

    <section class="grid gap-3 md:grid-cols-3">
        <div class="ds-stat">
            <p class="ds-stat__label"><x-icon name="key-round" :size="16" /><span>Command Integrity</span></p>
            <p class="ds-stat__hint">Signed envelopes, nonce replay checks, and strict hash policy on remote scripts.</p>
        </div>
        <div class="ds-stat">
            <p class="ds-stat__label"><x-icon name="power" :size="16" /><span>Operational Containment</span></p>
            <p class="ds-stat__hint">Kill switch, retry windows, and controlled rollout settings reduce blast radius.</p>
        </div>
        <div class="ds-stat">
            <p class="ds-stat__label"><x-icon name="server" :size="16" /><span>Environment Posture</span></p>
            <p class="ds-stat__hint">Production-safe <code>.env</code> controls for HTTPS, debug, session cookie, and environment profile.</p>
        </div>
    </section>

    <x-ui.card title="Checklist" icon="list-checks">
        <x-slot:actions>
            <x-ui.badge :tone="$criticalWarnings > 0 ? 'danger' : 'neutral'" icon="siren">Critical Open: {{ $criticalWarnings }}</x-ui.badge>
            <x-ui.badge :tone="$highWarnings > 0 ? 'warning' : 'neutral'" icon="triangle-alert">High Open: {{ $highWarnings }}</x-ui.badge>
            <span class="ds-chip">{{ count($controls) }} controls</span>
        </x-slot:actions>

        @if ($ordered->isEmpty())
            <x-ui.empty title="No security controls were reported." text="The checks run when this page opens. Reload the page to run them again." icon="shield-check" />
        @else
        <div class="grid gap-3 lg:grid-cols-2">
            @foreach($ordered as $control)
                @php
                    $statusKey = strtolower((string) ($control['status'] ?? 'info'));
                    $priorityKey = strtolower((string) ($control['priority'] ?? 'medium'));
                    $tone = $toneMap[$statusKey] ?? $toneMap['info'];
                    $priorityTone = $priorityMap[$priorityKey] ?? $priorityMap['medium'];
                @endphp
                <div class="ds-stat min-w-0 break-words" @if ($statusKey === 'warning') data-tone="warning" @elseif ($statusKey === 'good') data-tone="success" @endif>
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h4 class="break-words text-base font-semibold">{{ $control['title'] }}</h4>
                            <p class="mt-2 text-sm" style="color:var(--ds-text-2)">{{ $control['description'] }}</p>
                        </div>
                        <div class="flex flex-col items-end gap-1">
                            <x-ui.badge :tone="$tone['tone']" :icon="$tone['icon']" :label="$tone['label']" />
                            <x-ui.badge :tone="$priorityTone['tone']" :icon="$priorityTone['icon']" :label="$priorityTone['label']" />
                        </div>
                    </div>
                    <div class="mt-3">
                        <x-ui.button variant="secondary" size="sm" icon="arrow-right" :href="$control['action_route']">{{ $control['action_label'] }}</x-ui.button>
                    </div>
                </div>
            @endforeach
        </div>
        @endif
    </x-ui.card>
    </div>
</x-admin-layout>
