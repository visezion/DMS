<x-admin-layout title="Endpoint intelligence and legacy tools" heading="Endpoint intelligence and legacy tools">
    @php $user = auth()->user(); $can = fn (string $p) => $user && $user->hasPermission($p); @endphp
    @include('partials.modern-desk.automation-leftovers', ['part' => 'legacy'])
    <div data-al-classic><x-ui.page-header title="Endpoint intelligence and legacy tools" description="Older AI and remediation pages" help="The earlier AI, autonomy and remediation pages are still here with all their data. New automation is built as workflows, which have approvals, a dry run and a full audit trail." icon="activity">
        <x-ui.button :href="route('admin.automation.index')">Back to Automation</x-ui.button>
    </x-ui.page-header></div>

    <x-ui.card title="Endpoint intelligence (current)" icon="activity" data-intelligence-links data-al-classic>
        <ul class="space-y-2 text-sm">
            @if ($can('health.read'))<li class="flex items-center gap-2"><x-icon name="heart-pulse" :size="16" /><a class="underline" href="{{ route('admin.intelligence.health') }}">Fleet health</a></li>@endif
            @if ($can('risk.read'))<li class="flex items-center gap-2"><x-icon name="shield-alert" :size="16" /><a class="underline" href="{{ route('admin.intelligence.risk') }}">Risk dashboard</a></li>@endif
            @if ($can('incidents.read'))<li class="flex items-center gap-2"><x-icon name="siren" :size="16" /><a class="underline" href="{{ route('admin.intelligence.incidents') }}">Incidents</a></li>@endif
            @if ($can('assistant.use'))<li class="flex items-center gap-2"><x-icon name="sparkles" :size="16" /><span><a class="underline" href="{{ route('admin.intelligence.assistant') }}">Assistant</a> (answers from the same AI model setting as the AI helpers)</span></li>@endif
        </ul>
    </x-ui.card>

    <section class="rounded-2xl border bg-white p-5 shadow-sm" style="border-color:var(--ds-warning-bd)" data-legacy-links data-al-classic>
        <h3 class="mb-1 flex items-center gap-2 font-semibold"><x-icon name="history" :size="16" /><span>Legacy (kept working, no new features)</span></h3>
        <p class="mb-3 text-sm" style="color:var(--ds-text-2)">These overlap with workflows. Their data and routes are unchanged. Prefer a workflow for anything new.</p>
        <ul class="space-y-2 text-sm">
            @if ($can('remediation.read'))<li><a class="underline" href="{{ route('admin.intelligence.remediation') }}">Remediation</a> <span class="ds-chip" data-tone="warning">legacy</span></li>
            <li><a class="underline" href="{{ route('admin.intelligence.actions') }}">Action history</a> <span class="ds-chip" data-tone="warning">legacy</span></li>@endif
            @if ($can('remediation.approve'))<li><a class="underline" href="{{ route('admin.intelligence.approvals') }}">Approvals (remediation)</a> <span class="ds-chip" data-tone="warning">legacy</span> Workflow approvals are decided on the run page instead.</li>@endif
            @if ($can('autonomy.manage'))<li><a class="underline" href="{{ route('admin.intelligence.autonomy') }}">Autonomy</a> <span class="ds-chip" data-tone="warning">legacy, experimental</span></li>@endif
            @if ($can('autonomous.read'))<li><a class="underline" href="{{ route('admin.intelligence.autonomous.decisions') }}">Autonomous decisions</a> <span class="ds-chip" data-tone="warning">legacy, experimental</span></li>
            <li><a class="underline" href="{{ route('admin.intelligence.autonomous.policies') }}">Autonomous policies</a> <span class="ds-chip" data-tone="warning">legacy, experimental</span></li>
            <li><a class="underline" href="{{ route('admin.intelligence.autonomous.mappings') }}">Risk mappings</a> <span class="ds-chip" data-tone="warning">legacy, experimental</span></li>
            <li><a class="underline" href="{{ route('admin.intelligence.autonomous.catalog') }}">Action catalog</a> <span class="ds-chip" data-tone="warning">legacy</span></li>
            <li><a class="underline" href="{{ route('admin.intelligence.autonomous.simulate') }}">Simulation</a> <span class="ds-chip" data-tone="warning">legacy</span></li>@endif
        </ul>
    </section>
</x-admin-layout>
