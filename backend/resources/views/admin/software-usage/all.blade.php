<x-software-usage.page title="All programs" description="The programs used most on your PCs" :days="$days" periodRoute="admin.software-usage.all" :periodParams="['q' => $q]">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-end justify-between gap-2">
            <div>
                <h3 class="font-semibold text-slate-900">Top programs by hours</h3>
                <p class="mt-1 text-sm text-slate-600">Every program that ran on a PC that reports usage, most hours first, with the number of PCs that used it. Programs inside the Windows folder and the DMS agent itself are left out.</p>
            </div>
            <form method="get" action="{{ route('admin.software-usage.all') }}" class="flex items-end gap-2" data-search>
                <input type="hidden" name="days" value="{{ $days }}">
                <label class="text-xs">Search<input name="q" value="{{ $q }}" maxlength="100" class="mt-1 block w-56 rounded border-slate-300 text-sm"></label>
                <x-ui.button size="sm" type="submit">Search</x-ui.button>
            </form>
        </div>
        @if ($coverage['reporting'] === 0)
            <div class="mt-4 rounded-xl border border-dashed border-slate-300 p-4 text-sm text-slate-600" data-no-usage>
                <p class="font-medium text-slate-800">No PC has reported program usage in this period.</p>
                <p class="mt-1">PCs report once their agent is version 1.14.0 or newer. The first reports arrive within an hour of the update.</p>
            </div>
        @elseif ($programs === [])
            <p class="mt-4 text-sm text-slate-600" data-no-match>No program matches your search.</p>
        @else
            <div class="mt-4 overflow-x-auto"><table class="min-w-full text-sm" data-all-programs>
                <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">Program file</th><th class="py-2 pr-3">Product</th><th class="py-2 pr-3">Publisher</th><th class="py-2 pr-3">PCs</th><th class="py-2 pr-3">Hours</th><th class="py-2 pr-3">Launches</th><th></th></tr></thead>
                <tbody>
                @foreach ($programs as $row)
                    <tr class="border-t border-slate-100" data-exe="{{ $row->exe_key }}">
                        <td class="py-2 pr-3 font-medium" translate="no">{{ $row->exe }}</td>
                        <td class="py-2 pr-3" translate="no">{{ $row->product }}</td>
                        <td class="py-2 pr-3" translate="no">{{ $row->publisher }}</td>
                        <td class="py-2 pr-3" translate="no">{{ (int) $row->pcs }}</td>
                        <td class="py-2 pr-3" translate="no">{{ number_format(((int) $row->minutes) / 60, 1) }}</td>
                        <td class="py-2 pr-3" translate="no">{{ (int) $row->launches }}</td>
                        <td class="py-2 text-right whitespace-nowrap">
                            @if (isset($tracked[$row->exe_key]))
                                <span class="text-xs text-slate-500"><span>Tracked as</span> <span translate="no">{{ implode(', ', $tracked[$row->exe_key]) }}</span></span>
                            @elseif ($can['manage'])
                                <x-ui.button size="sm" :href="route('admin.software-usage.create', ['exe' => $row->exe, 'name' => (string) ($row->product ?: pathinfo((string) $row->exe, PATHINFO_FILENAME))])">Track as a licensed program</x-ui.button>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <p class="mt-3 text-xs text-slate-500">Showing at most 200 programs.</p>
        @endif
    </section>
</x-software-usage.page>
