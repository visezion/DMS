<x-printing.page title="Printing settings" description="Turn printing on and choose who manages printers">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <form method="post" action="{{ route('admin.printing.settings.update') }}" class="space-y-4" data-printing-settings>@csrf
            @if ($enablePending)<p class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-950" data-enable-pending>The box below is ticked for you. Click Save to turn printing on.</p>@endif
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" value="1" @checked($enabled) @disabled(! $can['manage'])> Turn printing on for this organization</label>
            <fieldset class="space-y-2 text-sm" @disabled(! $can['manage'])>
                <legend class="font-semibold text-slate-900">Who manages the printers on PCs</legend>
                <label class="flex items-start gap-2"><input type="radio" name="printer_authority" value="dms" @checked($authority === 'dms')> <span>DMS. It adds the printers you assign and removes the ones it added.</span></label>
                <label class="flex items-start gap-2"><input type="radio" name="printer_authority" value="papercut_print_deploy" @checked($authority === 'papercut_print_deploy')> <span>PaperCut Print Deploy. DMS only installs the PaperCut client settings and never adds or removes a printer.</span></label>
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
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-papercut-link>
        <h3 class="font-semibold text-slate-900">PaperCut connection</h3>
        @if (! $papercutAvailable)
            <p class="mt-2 text-sm text-slate-600">The PaperCut connector is not available in this version.</p>
        @elseif ($papercut)
            <p class="mt-2 text-sm text-slate-600"><span>A PaperCut server is connected:</span> <strong translate="no">{{ $papercut->name }}</strong></p>
            @if ($can['integrations'])<p class="mt-2"><x-ui.button size="sm" :href="route('admin.integrations.edit', ['id' => $papercut->id, 'return' => 'printing-settings'])">Open the PaperCut connection</x-ui.button></p>@endif
        @else
            <p class="mt-2 text-sm text-slate-600">No PaperCut server is connected. This is optional.</p>
            @if ($can['integrations'])<p class="mt-2"><x-ui.button size="sm" icon="plus" :href="route('admin.integrations.create', ['connector' => 'papercut', 'return' => 'printing-settings'])">Connect PaperCut</x-ui.button></p>@endif
        @endif
    </section>
</x-printing.page>
