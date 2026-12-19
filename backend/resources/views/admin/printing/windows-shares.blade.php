<x-printing.page title="Shared printers of a print server" description="Choose the shared printers to add">
    @include('partials.modern-desk.printing-shares')
    <div data-pk-classic>
    <section class="ds-card p-5" data-windows-shares>
        <h3 class="font-semibold text-slate-900"><span translate="no">{{ \App\Services\Printing\PrintStatusText::serverName($server->name) }}</span> @if (trim((string) data_get($server->config, 'host')) !== '')<span class="font-normal text-slate-600" translate="no">({{ data_get($server->config, 'host') }})</span>@endif</h3>
        <p class="mt-1 text-sm text-slate-600">DMS read this list from the print server. Nothing was changed on the server. Tick the shared printers to add as printers in DMS.</p>
        @if ($shares === [] && ($unusable ?? []) !== [])
            <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950" data-unusable-shares>
                <p>These printer shares cannot be added yet, because a printer share name in DMS may only use letters, digits, single spaces, dot, dash and underscore:</p>
                <ul class="mt-1 list-disc pl-5">@foreach ($unusable as $u)<li translate="no">{{ $u }}</li>@endforeach</ul>
                <p class="mt-1">Give the share a simpler name on the print server (for example Lab-Printer-1), or add the printer by its own network address on the Printers page.</p>
            </div>
        @elseif ($shares === [])
            <p class="mt-3 text-sm text-slate-600" data-shares-empty>The print server has no shared printers.</p>
        @else
            <form method="post" action="{{ route('admin.printing.windows-shares.add', ['serverId' => $server->id]) }}" data-shares-form>@csrf
                <div class="mt-3 overflow-x-auto"><table class="min-w-full text-sm">
                    <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3"><input type="checkbox" data-select-all aria-label="Select all"></th><th class="py-2 pr-3">Shared printer</th><th class="py-2 pr-3">Comment</th><th class="py-2 pr-3">In DMS</th></tr></thead>
                    <tbody>
                    @foreach ($shares as $share)
                        @php $isPrinter = in_array(strtolower($share['name']), $have, true); @endphp
                        <tr class="border-t border-slate-100" data-share="{{ $share['name'] }}">
                            <td class="py-2 pr-3">@if (! $isPrinter)<input type="checkbox" name="shares[]" value="{{ $share['name'] }}" aria-label="{{ $share['name'] }}" data-pick>@endif</td>
                            <td class="py-2 pr-3 font-medium" translate="no">{{ $share['name'] }}</td>
                            <td class="py-2 pr-3" translate="no">{{ $share['comment'] }}</td>
                            <td class="py-2 pr-3">@if ($isPrinter)<x-ui.badge tone="success" label="Is a printer" />@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                @if (collect($shares)->contains(fn ($s) => str_contains($s['name'], ' ')))
                    <p class="mt-2 text-xs text-slate-600" data-space-note>Shared printers with a space in the name need DMS agent 1.13.1 or newer on the PC. A PC with an older agent does not get that printer yet and says so on its page; its other printers are not affected.</p>
                @endif
                @if (($unusable ?? []) !== [])
                    <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950" data-unusable-shares>
                        <p>These printer shares cannot be added yet, because a printer share name in DMS may only use letters, digits, single spaces, dot, dash and underscore:</p>
                        <ul class="mt-1 list-disc pl-5">@foreach ($unusable as $u)<li translate="no">{{ $u }}</li>@endforeach</ul>
                        <p class="mt-1">Give the share a simpler name on the print server (for example Lab-Printer-1), or add the printer by its own network address on the Printers page.</p>
                    </div>
                @elseif ($dropped > 0)
                    <p class="mt-2 text-xs text-slate-500">Some shares were left out because DMS cannot use their names (hidden shares, or names with unusual characters).</p>
                @endif
                <div class="mt-3 flex flex-wrap items-center gap-3"><x-ui.button size="sm" type="submit" icon="plus" data-shares-submit>Add the chosen shares as printers</x-ui.button><span class="text-xs text-slate-600">Chosen: <span data-shares-count>0</span></span></div>
            </form>
            <script>
                (function () {
                    var form = document.querySelector('[data-shares-form]');
                    if (!form) { return; }
                    var all = form.querySelector('[data-select-all]');
                    var picks = form.querySelectorAll('[data-pick]');
                    var count = form.querySelector('[data-shares-count]');
                    var submit = form.querySelector('[data-shares-submit]');
                    function update() {
                        var n = form.querySelectorAll('[data-pick]:checked').length;
                        if (count) { count.textContent = String(n); }
                        if (submit) { submit.disabled = n === 0; }
                        if (all) { all.checked = n > 0 && n === picks.length; }
                    }
                    if (all) { all.addEventListener('change', function () { picks.forEach(function (c) { c.checked = all.checked; }); update(); }); }
                    picks.forEach(function (c) { c.addEventListener('change', update); });
                    update();
                })();
            </script>
        @endif
        <p class="mt-3 text-sm"><a class="underline" href="{{ route('admin.printing.servers') }}">Back to the print servers</a></p>
    </section>
    </div>
</x-printing.page>
