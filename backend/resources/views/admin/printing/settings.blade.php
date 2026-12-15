<x-printing.page title="Printing settings" description="Turn printing on and choose who manages printers">
    <x-ui.hero :tone="$enabled ? 'success' : 'warning'" icon="printer" :title="$enabled ? 'Printing is on' : 'Printing is off'" data-printing-settings-hero>
        <x-ui.badge :tone="$enabled ? 'success' : 'warning'" :label="$enabled ? 'Turned on' : 'Turned off'" />
    </x-ui.hero>
    <x-ui.card title="Printing" icon="settings">
        <form method="post" action="{{ route('admin.printing.settings.update') }}" class="space-y-4" data-printing-settings>@csrf
            @if ($enablePending)<x-ui.alert tone="warning" data-enable-pending>The box below is ticked for you. Click Save to turn printing on.</x-ui.alert>@endif
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" value="1" @checked($enabled) @disabled(! $can['manage'])> Turn printing on for this organization</label>
            <fieldset class="space-y-2 text-sm" @disabled(! $can['manage'])>
                <legend class="mb-2 font-semibold text-slate-900">Who manages the printers on PCs</legend>
                <div class="grid gap-3 md:grid-cols-2">
                    <x-ui.choice name="printer_authority" value="dms" :checked="$authority === 'dms'" icon="printer" title="DMS" text="It adds the printers you assign and removes the ones it added." />
                    <x-ui.choice name="printer_authority" value="papercut_print_deploy" :checked="$authority === 'papercut_print_deploy'" icon="file-text" title="PaperCut Print Deploy" text="DMS only installs the PaperCut client settings and never adds or removes a printer." />
                </div>
            </fieldset>
            <label class="block text-sm">PaperCut client package (optional)
                <select name="papercut_package_version_id" class="mt-1 block w-full max-w-md rounded border-slate-300 text-sm" @disabled(! $can['manage'])>
                    <option value="">None</option>
                    @php $likePapercut = array_values(array_filter($versions, fn ($v) => $v['papercut'])); $otherPackages = array_values(array_filter($versions, fn ($v) => ! $v['papercut'])); $groupLabels = \App\Services\Printing\PrintingFieldLabels::translate(['like' => 'Looks like PaperCut', 'other' => 'Other packages']); @endphp
                    @if ($likePapercut !== [])
                        <optgroup label="{{ $groupLabels['like'] }}" data-papercut-like>@foreach ($likePapercut as $v)<option value="{{ $v['id'] }}" @selected($packageVersionId === $v['id'])>{{ $v['label'] }}</option>@endforeach</optgroup>
                    @endif
                    @if ($otherPackages !== [])
                        <optgroup label="{{ $groupLabels['other'] }}" data-papercut-other>@foreach ($otherPackages as $v)<option value="{{ $v['id'] }}" @selected($packageVersionId === $v['id'])>{{ $v['label'] }}</option>@endforeach</optgroup>
                    @endif
                </select>
                <span class="mt-1 block text-xs text-slate-500">Set by the PaperCut client page when you upload the client folder there. The MSI alone does not install: it needs the files next to it. DMS ships no PaperCut files.</span>
                <a class="mt-1 block text-xs underline" href="{{ route('admin.printing.papercut-client') }}">Open the PaperCut client page</a>
            </label>
            @if ($can['manage'])<x-ui.button variant="primary" type="submit">Save</x-ui.button>@endif
        </form>
    </x-ui.card>
    <x-ui.card title="PaperCut connection" icon="plug" data-papercut-link>
        @if (! $papercutAvailable)
            <p class="mt-2 text-sm text-slate-600">The PaperCut connector is not available in this version.</p>
        @elseif ($papercut)
            <p class="mt-2 text-sm text-slate-600"><span>A PaperCut server is connected:</span> <strong translate="no">{{ $papercut->name }}</strong></p>
            @if ($can['integrations'])<p class="mt-2"><x-ui.button size="sm" :href="route('admin.integrations.edit', ['id' => $papercut->id, 'return' => 'printing-settings'])">Open the PaperCut connection</x-ui.button></p>@endif
        @else
            <p class="mt-2 text-sm text-slate-600">No PaperCut server is connected. This is optional.</p>
            @if ($can['integrations'])<p class="mt-2"><x-ui.button size="sm" icon="plus" :href="route('admin.integrations.create', ['connector' => 'papercut', 'return' => 'printing-settings'])">Connect PaperCut</x-ui.button></p>@endif
        @endif
    </x-ui.card>
</x-printing.page>
