<section id="papercut" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-papercut-card>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="font-semibold text-slate-900">PaperCut</h3>
        @if ($papercutInstance === null)
            @if ($can['integrations'])
                <x-ui.button size="sm" icon="plus" :href="route('admin.integrations.create', ['connector' => 'papercut', 'return' => 'printing'])">Connect PaperCut</x-ui.button>
            @endif
        @elseif ($can['integrations'])
            <a class="text-sm underline" href="{{ route('admin.integrations.edit', ['id' => $papercutInstance->id, 'return' => 'printing']) }}">Configure the connector</a>
        @endif
    </div>
    <x-printing.papercut-health class="mt-3" />
    @if ($papercutInstance === null)
        <p class="mt-2 text-sm text-slate-600">Not connected. Only needed if your organization runs PaperCut with its own licence. DMS only reads from PaperCut and never changes anything in it.</p>
    @else
        @if (! $papercutInstance->enabled)
            <p class="mt-2 text-sm text-amber-900" data-papercut-off>The PaperCut connection is turned off. Turn it on in the connector to see its status.</p>
            @if ((string) $papercutInstance->last_error !== '')
                <p class="mt-1 text-sm text-rose-900" data-papercut-last-error><span>The last test failed:</span> <span>{{ mb_substr(app(\App\Services\Integrations\ConnectorManager::class)->scrub($papercutInstance, (string) $papercutInstance->last_error), 0, 300) }}</span></p>
            @endif
        @elseif ($papercutStatus === null)
            <p class="mt-2 text-sm text-slate-600" data-papercut-unchecked>The status has not been read yet. Use Refresh status.</p>
        @else
            <div class="mt-3 grid gap-3 sm:grid-cols-4" data-papercut-status>
                <x-ui.stat label="PaperCut answers" :value="$papercutStatus['ok'] ? 'Yes' : 'No'" :tone="$papercutStatus['ok'] ? null : 'warning'" :icon="$papercutStatus['ok'] ? 'circle-check' : 'triangle-alert'" />
                <x-ui.stat label="PaperCut users" :value="$papercutStatus['total_users'] ?? '-'" icon="users" />
                <x-ui.stat label="Printers in error" :value="$papercutStatus['printers_in_error'] ?? '-'" :tone="($papercutStatus['printers_in_error'] ?? 0) > 0 ? 'warning' : null" icon="printer" />
                <x-ui.stat label="Checked" :value="\Illuminate\Support\Carbon::parse($papercutStatus['checked_at'])->format('Y-m-d H:i')" icon="clock" />
            </div>
            @if (! empty($papercutStatus['error']))
                <p class="mt-2 text-sm text-rose-900" data-papercut-error>{{ $papercutStatus['error'] }}</p>
            @endif
        @endif
        @if ($can['manage'] && ! $papercutInstance->enabled)
            <p class="mt-2 text-xs text-slate-600" data-papercut-actions-off>Refresh status and Check a username are available when the connector is turned on.</p>
        @elseif ($can['manage'])
            <div class="mt-3 flex flex-wrap items-end gap-3">
                <form method="post" action="{{ route('admin.printing.papercut.refresh') }}">@csrf<x-ui.button size="sm" type="submit" icon="refresh-cw">Refresh status</x-ui.button></form>
                <form method="post" action="{{ route('admin.printing.papercut.check-user') }}" class="flex items-end gap-2" data-papercut-check>@csrf
                    <label class="text-xs">Check a username<input name="username" value="{{ old('username') }}" maxlength="64" required class="mt-1 block w-48 rounded border-slate-300 text-sm" placeholder="jsmith"></label>
                    <x-ui.button size="sm" type="submit">Check</x-ui.button>
                </form>
            </div>
            @if (session('papercut_check'))
                @php $pc = session('papercut_check'); @endphp
                <p class="mt-2 text-sm {{ $pc['exists'] ? 'text-emerald-900' : 'text-amber-900' }}" data-papercut-check-result>
                    @if ($pc['exists']) The user {{ $pc['username'] }} exists in PaperCut. @else The user {{ $pc['username'] }} does not exist in PaperCut. @endif
                </p>
            @endif
        @endif
    @endif
    <p class="mt-3 text-sm text-slate-600" data-papercut-package>
        @if ($papercutPackage)
            The PaperCut client is uploaded. It goes to the groups you choose on the PaperCut client page.
        @else
            The PaperCut client is not uploaded yet.
        @endif
        <a class="underline" href="{{ route('admin.printing.papercut-client') }}">{{ $papercutPackage ? 'Open the PaperCut client page' : 'Set up the PaperCut client' }}</a>
    </p>
    <p class="mt-2 text-xs text-slate-500">Who manages the printers: {{ $summary['authority'] === 'papercut_print_deploy' ? 'PaperCut Print Deploy. DMS only sends the PaperCut client settings and never adds or removes a printer.' : 'DMS. DMS adds and removes printers on PCs; PaperCut only counts the pages.' }} You change this in Printing settings.</p>
</section>
