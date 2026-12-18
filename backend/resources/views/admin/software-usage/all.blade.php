<x-software-usage.page title="All programs" description="The programs used most on your PCs" :days="$days" periodRoute="admin.software-usage.all" :periodParams="['q' => $q]">
    {{-- Modern view only: the leaderboard (partials/modern-desk/software-usage-all); it hides the classic card marked data-suall-classic. --}}
    @include('partials.modern-desk.assets-kit')
    @include('partials.modern-desk.software-usage-all')
    <x-ui.card title="Top programs by hours" description="Every program that ran on a PC that reports usage, most hours first, with the number of PCs that used it. Programs inside the Windows folder and the DMS agent itself are left out." icon="activity" data-suall-classic>
        <x-slot:actions>
            <form method="get" action="{{ route('admin.software-usage.all') }}" class="flex items-end gap-2" data-search>
                <input type="hidden" name="days" value="{{ $days }}">
                <label class="text-xs">Search<input name="q" value="{{ $q }}" maxlength="100" class="ds-input mt-1 block w-56"></label>
                <x-ui.button size="sm" icon="search" type="submit">Search</x-ui.button>
            </form>
        </x-slot:actions>
        @if ($coverage['reporting'] === 0)
            <x-ui.empty icon="activity" title="No PC has reported program usage in this period." text="PCs report once their agent is version 1.14.0 or newer. The first reports arrive within an hour of the update." data-no-usage />
        @elseif ($programs === [])
            <x-ui.empty icon="search" title="No program matches your search." data-no-match />
        @else
            <div class="ds-table-wrap"><table class="ds-table" data-all-programs>
                <thead><tr><th>Program file</th><th>Product</th><th>Publisher</th><th>PCs</th><th>Hours</th><th>Launches</th><th></th></tr></thead>
                <tbody>
                @foreach ($programs as $row)
                    <tr data-exe="{{ $row->exe_key }}">
                        <td class="font-medium" translate="no">{{ $row->exe }}</td>
                        <td translate="no">{{ $row->product }}</td>
                        <td translate="no">{{ $row->publisher }}</td>
                        <td translate="no">{{ (int) $row->pcs }}</td>
                        <td translate="no">{{ number_format(((int) $row->minutes) / 60, 1) }}</td>
                        <td translate="no">{{ (int) $row->launches }}</td>
                        <td class="text-right whitespace-nowrap">
                            @if (isset($tracked[$row->exe_key]))
                                <span class="inline-flex items-center gap-1 text-xs text-slate-500"><x-icon name="circle-check" :size="16" /><span>Tracked as</span> <span translate="no">{{ implode(', ', $tracked[$row->exe_key]) }}</span></span>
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
    </x-ui.card>
</x-software-usage.page>
