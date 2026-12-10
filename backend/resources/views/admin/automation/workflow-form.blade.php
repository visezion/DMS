<x-admin-layout title="New workflow" heading="New workflow">
    <x-ui.page-header title="New workflow" description="Trigger, conditions and steps" help="A workflow is a trigger, optional conditions and a list of steps. It is saved as a draft: it cannot run for real until a person publishes it." icon="bot" />
    @if ($errors->any())<x-ui.alert tone="danger" data-form-errors>@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif
    <form method="post" action="{{ route('admin.automation.workflows.store') }}" class="space-y-3">
        @csrf
        @if ($template)<input type="hidden" name="template" value="{{ $template }}">@endif
        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700" data-workflow-guide>
            <p class="font-semibold">How a definition is written</p>
            <p class="mt-1">A workflow is one JSON object. It has a name, a trigger, optional targets and limits, and a list of steps. Each step has an id and an action; the box below starts with a working example. The actions you can use are listed under Available actions.</p>
        </div>
        <label class="block text-sm font-medium">Definition (JSON)
            <textarea name="definition" rows="28" class="mt-1 w-full rounded-lg border border-slate-300 p-2 font-mono text-xs" spellcheck="false">{{ old('definition', $json) }}</textarea>
        </label>
        <div class="flex gap-2">
            <x-ui.button type="submit" variant="primary">Save as draft</x-ui.button>
            <x-ui.button :href="route('admin.automation.index')">Cancel</x-ui.button>
        </div>
    </form>
    <details class="mt-4 rounded-2xl border border-slate-200 bg-white p-4" data-action-reference>
        <summary class="cursor-pointer font-semibold">Available actions</summary>
        <ul class="mt-2 space-y-1 text-sm">
            @foreach ($actions as $key => $action)
                <li><code>{{ $key }}</code> <span class="text-xs text-slate-500">({{ $action->risk() }})</span>: {{ $action->label() }}. {{ $action->describe() }}</li>
            @endforeach
        </ul>
        <p class="mt-2 text-xs text-slate-500">@verbatim Values can use {{ steps.STEP_ID.FIELD }}, {{ trigger.data.device_id }} and {{ run.id }}. @endverbatim Actions marked "change" need an approval.require step before them.</p>
    </details>
</x-admin-layout>
