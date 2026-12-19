<x-admin-layout title="Group Policy settings list" heading="Group Policy">
    @php
        $form = $editing;
        $optionLines = $form && is_array($form->options) ? collect($form->options)->map(fn ($l, $v) => $v.' = '.$l)->implode("\n") : '';
    @endphp
    <div class="space-y-5" data-gpo-catalog>
        @include('admin.group-policy.partials.subnav', ['title' => 'Group Policy settings list', 'description' => 'The settings the GPO editor offers', 'icon' => 'list-checks'])

        @include('partials.modern-desk.gpo-catalog')

        <div data-gl-classic>
        <x-ui.card title="Your own settings" icon="list-checks" :description='"Settings your organization added. They appear in every GPO under \"Your own settings\", with your label and allowed values."' flush>
            @if ($custom->isEmpty())
                <x-ui.empty icon="list-checks" title="None yet" text="Add a setting below when the built-in list does not have what you need (any Administrative Template value works)." />
            @else
                <div class="ds-table-wrap"><table class="ds-table" data-gpo-custom-table>
                    <thead><tr><th>Label</th><th>Applies to</th><th>Registry value</th><th>Type</th><th>Allowed values</th>@if ($canManage)<th></th>@endif</tr></thead>
                    <tbody>
                    @foreach ($custom as $c)
                        <tr data-gpo-custom="{{ $c->id }}">
                            <td><strong>{{ $c->label }}</strong>@if ($c->help)<div class="text-xs text-slate-500">{{ $c->help }}</div>@endif</td>
                            <td>{{ $c->class === 'USER' ? 'User' : 'Computer' }}</td>
                            <td><code class="text-xs">{{ $c->keyname }}\{{ $c->valuename }}</code></td>
                            <td>{{ $c->type }}</td>
                            <td class="text-xs">@if (is_array($c->options) && $c->options !== []){{ collect($c->options)->map(fn ($l, $v) => $v.' = '.$l)->implode(', ') }}@elseif ($c->range_min !== null){{ $c->range_min }} to {{ $c->range_max }}@else any @endif</td>
                            @if ($canManage)
                                <td class="whitespace-nowrap">
                                    <x-ui.button size="sm" variant="ghost" icon="pencil" :href="route('admin.gpo.catalog').'?edit='.$c->id">Edit</x-ui.button>
                                    <form method="POST" action="{{ route('admin.gpo.catalog.destroy', $c->id) }}" class="inline" onsubmit="return confirm('Remove this setting from the list? GPOs that set it keep the value.')">@csrf<x-ui.button type="submit" size="sm" variant="danger" icon="trash-2">Delete</x-ui.button></form>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-ui.card>
        </div>

        <x-ui.card title="Administrative Templates (ADMX)" icon="upload" description="Import an ADMX file with its ADML language file (for example from the Windows, Microsoft Edge, Google Chrome or Office template download). Its settings appear in every GPO under Imported Administrative Templates, grouped by the template's categories. Settings with lists or several values are skipped. The files are read only; nothing is copied to the domain." data-gpo-admx-templates>
            @if ($templates !== [])
                <ul class="mb-3 space-y-1 text-sm">
                    @foreach ($templates as $source => $count)
                        <li class="flex items-center gap-3"><code translate="no">{{ substr($source, 5) }}</code> {{ $count }} settings
                            @if ($canManage)<form method="POST" action="{{ route('admin.gpo.catalog.admx.destroy') }}" class="inline" onsubmit="return confirm('Remove this template from the list?')">@csrf<input type="hidden" name="source" value="{{ $source }}"><button type="submit" class="text-xs underline">Remove from the list</button></form>@endif</li>
                    @endforeach
                </ul>
            @else
                <p class="mb-3 text-sm text-slate-500">No templates imported yet.</p>
            @endif
            @if ($canManage)
                <form method="POST" action="{{ route('admin.gpo.catalog.admx') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">@csrf
                    <x-ui.field label="ADMX file" for="admx-file"><input id="admx-file" type="file" name="admx" accept=".admx" required class="ds-input"></x-ui.field>
                    <x-ui.field label="ADML file (en-US)" for="adml-file"><input id="adml-file" type="file" name="adml" accept=".adml" class="ds-input"></x-ui.field>
                    <x-ui.button type="submit" icon="upload">Import template</x-ui.button>
                </form>
            @endif
        </x-ui.card>

        @if ($canManage)
            <x-ui.card id="gl-catalog-form" :title='$form ? "Edit \"".$form->label."\"" : "Add a setting"' icon="plus" description="Use the registry value the Administrative Template (ADMX) writes; keys under Software\Policies are removed again when a GPO stops applying.">
                <form method="POST" action="{{ $form ? route('admin.gpo.catalog.update', $form->id) : route('admin.gpo.catalog.store') }}" class="grid gap-3 md:grid-cols-2" data-gpo-catalog-form>@csrf
                    <x-ui.field label="Label" for="c-label"><input id="c-label" class="ds-input" name="label" required maxlength="160" value="{{ old('label', $form?->label) }}" placeholder="Block access to the Microsoft Store"></x-ui.field>
                    <x-ui.field label="Applies to" for="c-class"><select id="c-class" class="ds-select" name="class">@foreach (['USER' => 'User (whoever signs in)', 'MACHINE' => 'Computer'] as $v => $l)<option value="{{ $v }}" @selected(old('class', $form?->class ?? 'USER') === $v)>{{ $l }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="Registry key (relative to the hive)" for="c-key"><input id="c-key" class="ds-input" name="keyname" required maxlength="600" value="{{ old('keyname', $form?->keyname) }}" placeholder="Software\Policies\Microsoft\WindowsStore"></x-ui.field>
                    <x-ui.field label="Value name" for="c-value"><input id="c-value" class="ds-input" name="valuename" required maxlength="255" value="{{ old('valuename', $form?->valuename) }}" placeholder="RemoveWindowsStore"></x-ui.field>
                    <x-ui.field label="Type" for="c-type"><select id="c-type" class="ds-select" name="type">@foreach (\App\Services\GroupPolicy\GpoRegistryEntry::EDITABLE_TYPES as $t)<option value="{{ $t }}" @selected(old('type', $form?->type ?? 'REG_DWORD') === $t)>{{ $t }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="Help text (optional)" for="c-help"><input id="c-help" class="ds-input" name="help" maxlength="500" value="{{ old('help', $form?->help) }}"></x-ui.field>
                    <x-ui.field label="Allowed values (optional), one per line: value = label" for="c-options" help="Leave empty to allow any value (or give a range for numbers).">
                        <textarea id="c-options" translate="no" class="ds-input font-mono text-xs" name="options" rows="4" placeholder="1 = On&#10;0 = Off">{{ old('options', $optionLines) }}</textarea>
                    </x-ui.field>
                    <div class="grid grid-cols-2 gap-3">
                        <x-ui.field label="Smallest number (optional)" for="c-min"><input id="c-min" type="number" min="0" class="ds-input" name="range_min" value="{{ old('range_min', $form?->range_min) }}"></x-ui.field>
                        <x-ui.field label="Largest number (optional)" for="c-max"><input id="c-max" type="number" min="0" class="ds-input" name="range_max" value="{{ old('range_max', $form?->range_max) }}"></x-ui.field>
                    </div>
                    <div class="md:col-span-2 flex gap-2">
                        <x-ui.button type="submit" variant="primary" :icon="$form ? 'circle-check' : 'plus'">{{ $form ? 'Save' : 'Add to the list' }}</x-ui.button>
                        @if ($form)<x-ui.button variant="ghost" :href="route('admin.gpo.catalog')">Cancel</x-ui.button>@endif
                    </div>
                </form>
            </x-ui.card>
        @endif

        <div data-gl-classic>
        <x-ui.card title="Built-in settings" :description="count($builtIn).' settings checked against the Windows Administrative Templates.'" flush>
            <div class="ds-table-wrap"><table class="ds-table" data-gpo-builtin-table>
                <thead><tr><th>Group</th><th>Setting</th><th>Applies to</th><th>Registry value</th></tr></thead>
                <tbody>
                @foreach ($builtIn as $b)
                    <tr><td class="text-xs">{{ $categories[$b['category']] ?? $b['category'] }}</td><td>{{ $b['label'] }}</td><td>{{ $b['class'] === 'USER' ? 'User' : 'Computer' }}</td><td><code class="text-xs">{{ $b['keyname'] }}\{{ $b['valuename'] }}</code></td></tr>
                @endforeach
                </tbody>
            </table></div>
        </x-ui.card>
        </div>
    </div>
</x-admin-layout>
