<x-admin-layout title="Endpoint intelligence and legacy tools" heading="Endpoint intelligence and legacy tools">
    @php $user = auth()->user(); $can = fn (string $p) => $user && $user->hasPermission($p); @endphp
    <x-ui.page-header title="Endpoint intelligence and legacy tools" description="Older AI and remediation pages" help="The earlier AI, autonomy and remediation pages are still here with all their data. New automation is built as workflows, which have approvals, a dry run and a full audit trail." icon="activity">
        <x-ui.button :href="route('admin.automation.index')">Back to Automation</x-ui.button>
    </x-ui.page-header>

    <div class="mb-4 rounded-2xl border border-slate-200 bg-white p-4" data-intelligence-links>
        <h3 class="mb-2 font-semibold">Endpoint intelligence (current)</h3>
        <ul class="space-y-1 text-sm">
            @if ($can('health.read'))<li><a class="underline" href="{{ route('admin.intelligence.health') }}">Fleet health</a></li>@endif
            @if ($can('risk.read'))<li><a class="underline" href="{{ route('admin.intelligence.risk') }}">Risk dashboard</a></li>@endif
            @if ($can('incidents.read'))<li><a class="underline" href="{{ route('admin.intelligence.incidents') }}">Incidents</a></li>@endif
            @if ($can('assistant.use'))<li><a class="underline" href="{{ route('admin.intelligence.assistant') }}">Assistant</a> (answers from the same AI model setting as the AI helpers)</li>@endif
        </ul>
    </div>

    <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4" data-legacy-links>
        <h3 class="mb-2 font-semibold">Legacy (kept working, no new features)</h3>
        <p class="mb-2 text-sm text-slate-700">These overlap with workflows. Their data and routes are unchanged. Prefer a workflow for anything new.</p>
        <ul class="space-y-1 text-sm">
            @if ($can('remediation.read'))<li><a class="underline" href="{{ route('admin.intelligence.remediation') }}">Remediation</a> <span class="rounded bg-amber-200 px-1 text-xs">legacy</span></li>
            <li><a class="underline" href="{{ route('admin.intelligence.actions') }}">Action history</a> <span class="rounded bg-amber-200 px-1 text-xs">legacy</span></li>@endif
            @if ($can('remediation.approve'))<li><a class="underline" href="{{ route('admin.intelligence.approvals') }}">Approvals (remediation)</a> <span class="rounded bg-amber-200 px-1 text-xs">legacy</span> Workflow approvals are decided on the run page instead.</li>@endif
            @if ($can('autonomy.manage'))<li><a class="underline" href="{{ route('admin.intelligence.autonomy') }}">Autonomy</a> <span class="rounded bg-amber-200 px-1 text-xs">legacy, experimental</span></li>@endif
            @if ($can('autonomous.read'))<li><a class="underline" href="{{ route('admin.intelligence.autonomous.decisions') }}">Autonomous decisions</a> <span class="rounded bg-amber-200 px-1 text-xs">legacy, experimental</span></li>
            <li><a class="underline" href="{{ route('admin.intelligence.autonomous.policies') }}">Autonomous policies</a> <span class="rounded bg-amber-200 px-1 text-xs">legacy, experimental</span></li>
            <li><a class="underline" href="{{ route('admin.intelligence.autonomous.mappings') }}">Risk mappings</a> <span class="rounded bg-amber-200 px-1 text-xs">legacy, experimental</span></li>
            <li><a class="underline" href="{{ route('admin.intelligence.autonomous.catalog') }}">Action catalog</a> <span class="rounded bg-amber-200 px-1 text-xs">legacy</span></li>
            <li><a class="underline" href="{{ route('admin.intelligence.autonomous.simulate') }}">Simulation</a> <span class="rounded bg-amber-200 px-1 text-xs">legacy</span></li>@endif
        </ul>
    </div>
</x-admin-layout>
