<x-admin-layout :title="$workflow->name" heading="Workflow">
    @php $L = \App\Support\AutomationLabels::class; $titleHtml = new \Illuminate\Support\HtmlString('<span translate="no">'.e($workflow->name).'</span>'); @endphp
    @include('partials.modern-desk.automation-leftovers', ['part' => 'show'])
    <div data-al-classic><x-ui.page-header :title="$titleHtml" :description="'Trigger: '.$L::trigger($workflow->trigger_type).($workflow->trigger_event ? ' - '.$L::event($workflow->trigger_event) : '')" help="Review its steps, run it as a dry run first, and publish it when it is ready." icon="bot">
        <x-ui.button :href="route('admin.automation.index')">All workflows</x-ui.button>
    </x-ui.page-header></div>
    @if (session('status'))<x-ui.alert tone="success" data-status>{{ session('status') }}</x-ui.alert>@endif
    {{-- The wrong-password message stands next to its field (confirm-password); the top box lists the other errors only. --}}
    @php $topErrors = collect($errors->toArray())->except('confirm_password')->flatten(); @endphp
    @if ($topErrors->isNotEmpty())<x-ui.alert tone="danger" data-errors>@foreach ($topErrors as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif

    @php
        $heroTone = match ($workflow->status) {
            'published' => 'success',
            'draft' => 'warning',
            default => 'neutral',
        };
    @endphp
    <x-ui.hero :tone="$heroTone" icon="bot" :title="$workflow->name" :data-title="true" data-workflow-state>
        <p class="flex flex-wrap items-center gap-2 text-sm"><span class="contents" data-al-classic><span>Status</span>: <x-intelligence.level :value="$workflow->status" :label="$L::status($workflow->status)" /><span>version</span> <span translate="no">{{ $workflow->version }}</span></span>
            @if ($workflow->origin === 'ai')<x-ui.badge tone="info" icon="sparkles" data-ai-origin>Drafted by AI: review every step before publishing</x-ui.badge>@endif
            @if ($workflow->pre_approved)<x-ui.badge tone="danger" icon="shield-alert" data-pre-approved>Pre-approved: changing steps run without an approval step</x-ui.badge>@endif</p>
        <div class="mt-3 rounded-lg border p-3 text-sm" style="border-color:var(--ds-border);background:var(--ds-surface-2)" data-target-preview>
            @if ($targetPreview['matched'] === 0)
                <p>This workflow names no devices of its own. A run acts on the device you pick, or on the device of the event that starts it.</p>
            @elseif ($targetPreview['too_many'])
                <p class="font-medium">{{ $targetPreview['matched'] }} devices match but the limit is {{ $targetPreview['max'] }}. A run does not start with more devices than the limit: raise the limit on purpose or narrow the targets.</p>
            @else
                <p>{{ $targetPreview['matched'] }} devices would run: <span translate="no">{{ implode(', ', $targetPreview['names']) }}@if ($targetPreview['matched'] > count($targetPreview['names'])) ...@endif</span></p>
            @endif
        </div>
        @if ($safety !== [])
            <x-ui.alert tone="warning" class="mt-3" data-safety-problems>@foreach ($safety as $p)<p>{{ $p }}</p>@endforeach</x-ui.alert>
        @endif
        <div class="mt-4 flex flex-wrap gap-2">
            @if ($can['publish'] && $workflow->status !== 'published')
                <form method="post" action="{{ route('admin.automation.workflows.publish', $workflow->id) }}" onsubmit="return confirm('Publish this workflow? Its scheduled and event triggers go live.')">@csrf<x-ui.button type="submit" variant="primary" icon="circle-check">Publish</x-ui.button></form>
            @endif
            @if ($can['run'] && $workflow->status === 'published')
                <form method="post" action="{{ route('admin.automation.workflows.run', $workflow->id) }}" class="flex items-center gap-2" onsubmit="return confirm('Run this workflow now? It acts on the devices it targets.')">@csrf
                    <select name="device_id" class="ds-select" style="width:auto" aria-label="Device"><option value="">Targets from the workflow</option>@foreach ($devices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select>
                    <x-ui.button type="submit" variant="primary" icon="play">Run now</x-ui.button></form>
            @endif
            @if ($can['edit'])
                <form method="post" action="{{ route('admin.automation.workflows.dry-run', $workflow->id) }}" class="flex items-center gap-2">@csrf
                    <select name="device_id" class="ds-select" style="width:auto" aria-label="Sample device"><option value="">No sample device</option>@foreach ($devices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select>
                    <x-ui.button type="submit" icon="flask-conical">Dry run</x-ui.button></form>
            @endif
            @if ($can['publish'] && $can['platform'] && $workflow->origin !== 'ai')
                <form method="post" action="{{ route('admin.automation.workflows.pre-approve', $workflow->id) }}">@csrf<input type="hidden" name="on" value="{{ $workflow->pre_approved ? 0 : 1 }}">
                    @unless ($workflow->pre_approved)<x-ui.confirm-password />@endunless
                    <x-ui.button type="submit">{{ $workflow->pre_approved ? 'Remove pre-approval' : 'Mark pre-approved' }}</x-ui.button></form>
            @endif
        </div>
    </x-ui.hero>

    {{-- Modern view: the recipe (flow of the definition) beside the run history; classic: the cards stay in one column. --}}
    <div class="al-split" style="display:contents">
    <div class="al-main" style="display:contents">
    @include('partials.modern-desk.automation-leftovers', ['part' => 'flow', 'alSource' => $can['edit'] ? 'textarea[name=definition]' : '[data-al-json]', 'alEdit' => (bool) $can['edit']])
    @if ($can['edit'])
        <x-ui.card title="Definition (JSON)" icon="file-text">
            <form method="post" action="{{ route('admin.automation.workflows.update', $workflow->id) }}" class="space-y-2">
                @csrf
                <label class="block text-sm font-medium">Definition (JSON). Saving makes this a new draft version and removes any pre-approval.
                    <textarea name="definition" rows="24" class="ds-textarea font-mono text-xs" spellcheck="false">{{ old('definition', $json) }}</textarea></label>
                <x-ui.button type="submit" icon="check">Save as new draft version</x-ui.button>
            </form>
        </x-ui.card>
    @else
        <x-ui.card title="Definition (JSON)" icon="file-text">
            <pre class="overflow-auto text-xs" data-al-json>{{ $json }}</pre>
        </x-ui.card>
    @endif
    </div>
    <div class="al-side" style="display:contents">
    <section class="mu-only al-runs-box" data-workflow-runs-mu aria-label="Runs">
        <p class="al-cap"><span>Runs</span></p>
        @if ($runs->isEmpty())
            <div class="al-empty al-glass"><x-icon name="history" :size="32" /><h3>No runs yet.</h3><p>Try a dry run first: it shows what the workflow would do without changing anything.</p></div>
        @else
            <ol class="al-runs al-glass">
                @foreach ($runs as $run)
                    @php $alT = match ($run->status) { 'succeeded' => 'ok', 'failed', 'timed_out', 'rejected' => 'bad', 'awaiting_approval', 'running', 'pending', 'waiting' => 'warn', default => '' }; @endphp
                    <li data-tone="{{ $alT }}" @if ($run->dry_run) data-dry @endif style="--i: {{ $loop->index }}">
                        <i aria-hidden="true"></i>
                        <a href="{{ route('admin.automation.runs.show', $run->id) }}">
                            <strong translate="no">{{ $run->created_at->isoFormat('lll') }}</strong>
                            <small>@if ($run->dry_run)<span>dry run</span>@else<span>{{ $run->trigger_type ? $L::trigger($run->trigger_type) : '' }}</span>@endif</small>
                            <span class="al-chip" data-tone="{{ $alT }}"><i></i><span>{{ $L::status($run->status) }}</span></span>
                        </a>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>

    <x-ui.card title="Runs" icon="history" data-workflow-runs data-al-classic>
        @if ($runs->isEmpty())
            <x-ui.empty title="No runs yet." text="Try a dry run first: it shows what the workflow would do without changing anything." icon="history" />
        @else
            <ol class="ds-timeline">
                @foreach ($runs as $run)
                    <x-ui.timeline-item :tone="match ($run->status) { 'succeeded' => 'success', 'failed', 'timed_out', 'rejected' => 'danger', 'awaiting_approval' => 'warning', 'running', 'pending', 'waiting' => 'info', default => 'neutral' }">
                        <div class="flex items-center justify-between gap-2 text-sm">
                            <a class="underline" href="{{ route('admin.automation.runs.show', $run->id) }}"><span translate="no">{{ $run->created_at->isoFormat('lll') }}</span>@if ($run->dry_run) (<span>dry run</span>)@endif</a>
                            <x-intelligence.level :value="$run->status" :label="$L::status($run->status)" />
                        </div>
                    </x-ui.timeline-item>
                @endforeach
            </ol>
        @endif
    </x-ui.card>
    </div>
    </div>

    @if ($can['publish'])
        <section class="rounded-2xl border border-rose-200 bg-white p-5 shadow-sm dark:border-rose-400/30" data-workflow-danger>
            <h3 class="flex items-center gap-2 font-semibold"><x-icon name="triangle-alert" :size="16" /><span>Archive</span></h3>
            <form method="post" action="{{ route('admin.automation.workflows.archive', $workflow->id) }}" class="mt-3" onsubmit="return confirm('Archive this workflow? Its runs in progress are stopped.')">@csrf<x-ui.button type="submit" variant="danger">Archive</x-ui.button></form>
        </section>
    @endif
</x-admin-layout>
