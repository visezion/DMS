<x-admin-layout title="New workflow" heading="New workflow">
    <x-ui.page-header title="New workflow" description="Trigger, conditions and steps" help="A workflow is a trigger, optional conditions and a list of steps. It is saved as a draft: it cannot run for real until a person publishes it." icon="bot" />
    @if ($errors->any())<x-ui.alert tone="danger" data-form-errors>@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif
    <div class="grid gap-4 lg:grid-cols-[minmax(0,2fr),minmax(0,1fr)]">
        <form method="post" action="{{ route('admin.automation.workflows.store') }}" class="min-w-0 space-y-3" data-workflow-form>
            @csrf
            <input type="hidden" name="template" value="{{ $template }}" data-workflow-template>
            <div class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700" data-workflow-guide>
                <p class="font-semibold">How a definition is written</p>
                <p class="mt-1">A workflow is one JSON object. It has a name, a trigger, optional targets and limits, and a list of steps. Each step has an id and an action; the box below starts with a working example. The actions you can use are listed next to the editor.</p>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white p-3" data-example-picker>
                <label class="block text-sm font-medium" for="workflow-example">Start from an example</label>
                <div class="mt-1 flex flex-wrap items-center gap-2">
                    <select id="workflow-example" class="min-w-0 flex-1 rounded-lg border border-slate-300 p-2 text-sm">
                        <option value="">Choose an example to fill the editor</option>
                        @foreach ($examples as $example)
                            <option value="{{ $example['key'] }}" data-template="{{ $example['template'] }}">{{ $example['label'] }}</option>
                        @endforeach
                    </select>
                    <button type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" data-example-apply>Use this example</button>
                </div>
                <p class="mt-1 text-xs text-slate-500" data-example-summary>Choosing an example replaces what is in the editor. You can edit it afterwards.</p>
                @foreach ($examples as $example)<span hidden data-example-text="{{ $example['key'] }}">{{ $example['summary'] }}</span>@endforeach
                @foreach ($examples as $example)<textarea hidden readonly tabindex="-1" aria-hidden="true" data-example-def="{{ $example['key'] }}">{{ $example['json'] }}</textarea>@endforeach
            </div>
            <label class="block text-sm font-medium">Definition (JSON)
                <textarea name="definition" rows="28" class="mt-1 w-full rounded-lg border border-slate-300 p-2 font-mono text-xs" spellcheck="false" data-workflow-definition>{{ old('definition', $json) }}</textarea>
            </label>
            <div class="flex gap-2">
                <x-ui.button type="submit" variant="primary">Save as draft</x-ui.button>
                <x-ui.button :href="route('admin.automation.index')">Cancel</x-ui.button>
            </div>
        </form>
        <aside class="min-w-0 self-start rounded-2xl border border-slate-200 bg-white p-4 lg:sticky lg:top-4" data-action-reference>
            <h3 class="font-semibold">Available actions</h3>
            <ul class="mt-2 max-h-[34rem] space-y-2 overflow-y-auto text-sm">
                @foreach ($actions as $key => $action)
                    <li class="break-words"><code translate="no">{{ $key }}</code> <span class="text-xs text-slate-500">({{ $action->risk() }})</span>: {{ $action->label() }}. {{ $action->describe() }}</li>
                @endforeach
            </ul>
            <p class="mt-2 text-xs text-slate-500">@verbatim Values can use {{ steps.STEP_ID.FIELD }}, {{ trigger.data.device_id }} and {{ run.id }}. @endverbatim Actions marked "change" need an approval.require step before them.</p>
        </aside>
    </div>
    <script>
        (function () {
            var form = document.querySelector('[data-workflow-form]');
            if (!form) { return; }
            var select = form.querySelector('#workflow-example');
            var box = form.querySelector('[data-workflow-definition]');
            var tpl = form.querySelector('[data-workflow-template]');
            var summary = form.querySelector('[data-example-summary]');
            var original = summary.textContent;
            select.addEventListener('change', function () {
                var opt = select.options[select.selectedIndex];
                var text = select.value ? form.querySelector('[data-example-text="' + select.value + '"]') : null;
                summary.textContent = text ? text.textContent : original;
            });
            form.querySelector('[data-example-apply]').addEventListener('click', function () {
                var key = select.value;
                var def = key ? form.querySelector('[data-example-def="' + key + '"]') : null;
                if (!def) { return; }
                box.value = def.value;
                tpl.value = select.options[select.selectedIndex].dataset.template || '';
                box.focus();
            });
        })();
    </script>
</x-admin-layout>
