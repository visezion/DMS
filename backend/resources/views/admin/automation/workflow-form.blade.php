<x-admin-layout title="New workflow" heading="New workflow">
    @include('partials.modern-desk.automation-leftovers', ['part' => 'form'])
    <div data-al-classic><x-ui.page-header title="New workflow" description="Trigger, conditions and steps" help="A workflow is a trigger, optional conditions and a list of steps. It is saved as a draft: it cannot run for real until a person publishes it." icon="bot" /></div>
    @if ($errors->any())<x-ui.alert tone="danger" data-form-errors>@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif
    <div class="grid gap-4 lg:grid-cols-[minmax(0,2fr),minmax(0,1fr)] al-editor">
        @include('partials.modern-desk.automation-leftovers', ['part' => 'flow', 'alSource' => '[data-workflow-definition]', 'alEdit' => true])
        <form method="post" action="{{ route('admin.automation.workflows.store') }}" class="min-w-0 space-y-4" data-workflow-form>
            @csrf
            <input type="hidden" name="template" value="{{ $template }}" data-workflow-template>
            <x-ui.alert tone="info" data-workflow-guide>
                <p class="font-semibold">How a definition is written</p>
                <p class="mt-1 text-sm">A workflow is one JSON object. It has a name, a trigger, optional targets and limits, and a list of steps. Each step has an id and an action; the box below starts with a working example. The actions you can use are listed next to the editor.</p>
            </x-ui.alert>
            <ol class="ds-steps">
                <x-ui.step number="1" state="current" title="Start from an example">
                    <div data-example-picker>
                        <label class="sr-only" for="workflow-example">Start from an example</label>
                        <div class="flex flex-wrap items-center gap-2">
                            <select id="workflow-example" class="ds-select min-w-0 flex-1">
                                <option value="">Choose an example to fill the editor</option>
                                @foreach ($examples as $example)
                                    <option value="{{ $example['key'] }}" data-template="{{ $example['template'] }}">{{ $example['label'] }}</option>
                                @endforeach
                            </select>
                            <button type="button" class="ds-btn ds-btn--secondary" data-example-apply>Use this example</button>
                        </div>
                        <p class="ds-help" data-example-summary>Choosing an example replaces what is in the editor. You can edit it afterwards.</p>
                        @foreach ($examples as $example)<span hidden data-example-text="{{ $example['key'] }}">{{ $example['summary'] }}</span>@endforeach
                        @foreach ($examples as $example)<textarea hidden readonly tabindex="-1" aria-hidden="true" data-example-def="{{ $example['key'] }}">{{ $example['json'] }}</textarea>@endforeach
                    </div>
                </x-ui.step>
                <x-ui.step number="2" title="Definition (JSON)">
                    <label class="block text-sm font-medium"><span class="sr-only">Definition (JSON)</span>
                        <textarea name="definition" rows="28" class="ds-textarea font-mono text-xs" spellcheck="false" data-workflow-definition>{{ old('definition', $json) }}</textarea>
                    </label>
                </x-ui.step>
                <x-ui.step number="3" title="Save as draft">
                    <div class="flex gap-2">
                        <x-ui.button type="submit" variant="primary" icon="check">Save as draft</x-ui.button>
                        <x-ui.button :href="route('admin.automation.index')">Cancel</x-ui.button>
                    </div>
                </x-ui.step>
            </ol>
        </form>
        <x-ui.card title="Available actions" icon="list-checks" class="min-w-0 self-start lg:sticky lg:top-4" data-action-reference>
            <ul class="max-h-[34rem] space-y-2 overflow-y-auto text-sm">
                @foreach ($actions as $key => $action)
                    <li class="break-words"><code translate="no">{{ $key }}</code> <span class="text-xs" style="color:var(--ds-muted)">(<span>{{ $action->risk() }}</span>)</span>: <span>{{ $action->label() }}</span>. <span>{{ $action->describe() }}</span></li>
                @endforeach
            </ul>
            <p class="mt-2 text-xs" style="color:var(--ds-muted)">@verbatim Values can use {{ steps.STEP_ID.FIELD }}, {{ trigger.data.device_id }} and {{ run.id }}. @endverbatim Actions marked "change" need an approval.require step before them.</p>
        </x-ui.card>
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
