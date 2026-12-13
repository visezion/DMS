<x-admin-layout :title="$workflow->name" heading="Workflow">
    @php $L = \App\Support\AutomationLabels::class; $titleHtml = new \Illuminate\Support\HtmlString('<span translate="no">'.e($workflow->name).'</span>'); $tone = ['published' => 'bg-green-100 text-green-800', 'draft' => 'bg-amber-100 text-amber-800', 'archived' => 'bg-slate-200 text-slate-700']; @endphp
    <x-ui.page-header :title="$titleHtml" :description="'Trigger: '.$L::trigger($workflow->trigger_type).($workflow->trigger_event ? ' - '.$L::event($workflow->trigger_event) : '')" help="Review its steps, run it as a dry run first, and publish it when it is ready." icon="bot">
        <x-ui.button :href="route('admin.automation.index')">All workflows</x-ui.button>
    </x-ui.page-header>
    @if (session('status'))<x-ui.alert tone="success" data-status>{{ session('status') }}</x-ui.alert>@endif
    {{-- The wrong-password message stands next to its field (confirm-password); the top box lists the other errors only. --}}
    @php $topErrors = collect($errors->toArray())->except('confirm_password')->flatten(); @endphp
    @if ($topErrors->isNotEmpty())<x-ui.alert tone="danger" data-errors>@foreach ($topErrors as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif

    <div class="mb-4 rounded-2xl border border-slate-200 bg-white p-4 text-sm" data-workflow-state>
        <p><span>Status</span>: <span class="rounded-full px-2 py-0.5 text-xs {{ $tone[$workflow->status] ?? '' }}">{{ $L::status($workflow->status) }}</span>, <span>version</span> <span translate="no">{{ $workflow->version }}</span>
            @if ($workflow->origin === 'ai')<span class="ml-2 rounded-full bg-violet-100 px-2 py-0.5 text-xs text-violet-800" data-ai-origin>Drafted by AI: review every step before publishing</span>@endif
            @if ($workflow->pre_approved)<span class="ml-2 rounded-full bg-rose-100 px-2 py-0.5 text-xs text-rose-800" data-pre-approved>Pre-approved: changing steps run without an approval step</span>@endif</p>
        <div class="mt-2 rounded-lg border border-slate-200 bg-slate-50 p-2 text-xs text-slate-700" data-target-preview>
            @if ($targetPreview['matched'] === 0)
                <p>This workflow names no devices of its own. A run acts on the device you pick, or on the device of the event that starts it.</p>
            @elseif ($targetPreview['too_many'])
                <p class="text-amber-900">{{ $targetPreview['matched'] }} devices match but the limit is {{ $targetPreview['max'] }}. A run does not start with more devices than the limit: raise the limit on purpose or narrow the targets.</p>
            @else
                <p>{{ $targetPreview['matched'] }} devices would run: <span translate="no">{{ implode(', ', $targetPreview['names']) }}@if ($targetPreview['matched'] > count($targetPreview['names'])) ...@endif</span></p>
            @endif
        </div>
        @if ($safety !== [])
            <div class="mt-2 rounded-lg bg-amber-50 p-2 text-amber-900" data-safety-problems>@foreach ($safety as $p)<p>{{ $p }}</p>@endforeach</div>
        @endif
        <div class="mt-3 flex flex-wrap gap-2">
            @if ($can['edit'])
                <form method="post" action="{{ route('admin.automation.workflows.dry-run', $workflow->id) }}" class="flex items-center gap-2">@csrf
                    <select name="device_id" class="rounded border border-slate-300 text-xs" aria-label="Sample device"><option value="">No sample device</option>@foreach ($devices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select>
                    <x-ui.button type="submit" icon="flask-conical">Dry run</x-ui.button></form>
            @endif
            @if ($can['run'] && $workflow->status === 'published')
                <form method="post" action="{{ route('admin.automation.workflows.run', $workflow->id) }}" class="flex items-center gap-2" onsubmit="return confirm('Run this workflow now? It acts on the devices it targets.')">@csrf
                    <select name="device_id" class="rounded border border-slate-300 text-xs" aria-label="Device"><option value="">Targets from the workflow</option>@foreach ($devices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select>
                    <x-ui.button type="submit" variant="primary" icon="play">Run now</x-ui.button></form>
            @endif
            @if ($can['publish'] && $workflow->status !== 'published')
                <form method="post" action="{{ route('admin.automation.workflows.publish', $workflow->id) }}" onsubmit="return confirm('Publish this workflow? Its scheduled and event triggers go live.')">@csrf<x-ui.button type="submit" variant="primary" icon="circle-check">Publish</x-ui.button></form>
            @endif
            @if ($can['publish'])
                <form method="post" action="{{ route('admin.automation.workflows.archive', $workflow->id) }}" onsubmit="return confirm('Archive this workflow? Its runs in progress are stopped.')">@csrf<x-ui.button type="submit" variant="danger">Archive</x-ui.button></form>
            @endif
            @if ($can['publish'] && $can['platform'] && $workflow->origin !== 'ai')
                <form method="post" action="{{ route('admin.automation.workflows.pre-approve', $workflow->id) }}">@csrf<input type="hidden" name="on" value="{{ $workflow->pre_approved ? 0 : 1 }}">
                    @unless ($workflow->pre_approved)<x-ui.confirm-password />@endunless
                    <x-ui.button type="submit">{{ $workflow->pre_approved ? 'Remove pre-approval' : 'Mark pre-approved' }}</x-ui.button></form>
            @endif
        </div>
    </div>

    @if ($can['edit'])
        <form method="post" action="{{ route('admin.automation.workflows.update', $workflow->id) }}" class="mb-4 space-y-2">
            @csrf
            <label class="block text-sm font-medium">Definition (JSON). Saving makes this a new draft version and removes any pre-approval.
                <textarea name="definition" rows="24" class="mt-1 w-full rounded-lg border border-slate-300 p-2 font-mono text-xs" spellcheck="false">{{ old('definition', $json) }}</textarea></label>
            <x-ui.button type="submit">Save as new draft version</x-ui.button>
        </form>
    @else
        <pre class="mb-4 overflow-auto rounded-2xl border border-slate-200 bg-white p-4 text-xs">{{ $json }}</pre>
    @endif

    <div class="rounded-2xl border border-slate-200 bg-white p-4" data-workflow-runs>
        <h3 class="mb-2 font-semibold">Runs</h3>
        @forelse ($runs as $run)
            <div class="flex items-center justify-between border-t border-slate-100 py-2 first:border-t-0 text-sm">
                <a class="underline" href="{{ route('admin.automation.runs.show', $run->id) }}"><span translate="no">{{ $run->created_at->isoFormat('lll') }}</span>@if ($run->dry_run) (<span>dry run</span>)@endif</a>
                <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs">{{ $L::status($run->status) }}</span>
            </div>
        @empty
            <p class="text-sm text-slate-600">No runs yet.</p>
        @endforelse
    </div>
</x-admin-layout>
