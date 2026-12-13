<x-printing.page title="Print profiles" description="Printers and settings for groups and PCs">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="font-semibold text-slate-900">All print profiles</h3>
                <p class="mt-1 text-sm text-slate-600">A print profile is a ready-made printer setup: which printers a PC gets, how they print (for example black and white, two-sided, A4), which one is the default, and the PaperCut client. Give it to a group and every PC in the group gets it.</p>
            </div>
            @if ($can['manage'])<x-ui.button variant="primary" size="sm" icon="plus" :href="route('admin.printing.profiles.create')">New print profile</x-ui.button>@endif
        </div>

        @if ($profiles->isEmpty())
            <div class="mt-4 rounded-xl border border-dashed border-slate-300 p-4 text-sm text-slate-600" data-no-profiles>
                <p class="font-medium text-slate-800">No print profiles yet.</p>
                <p class="mt-1">Make one in three steps: choose printers, choose how they print, give the profile to a group.</p>
            </div>
        @else
            <div class="mt-4 overflow-x-auto"><table class="min-w-full text-sm">
                <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">Name</th><th class="py-2 pr-3">Printers</th><th class="py-2 pr-3">Given to</th><th class="py-2 pr-3">PCs</th><th class="py-2 pr-3">Priority</th><th class="py-2 pr-3">State</th><th></th></tr></thead>
                <tbody>
                @foreach ($profiles as $p)
                    @php $given = $assignments->get($p->id, collect()); @endphp
                    <tr class="border-t border-slate-100" data-profile="{{ $p->id }}">
                        <td class="py-2 pr-3 font-medium"><a class="underline" href="{{ route('admin.printing.profiles.show', ['profileId' => $p->id]) }}" translate="no">{{ $p->name }}</a></td>
                        <td class="py-2 pr-3">{{ (int) ($printerCounts[$p->id] ?? 0) }}</td>
                        <td class="py-2 pr-3"><span>{{ $given->where('target_type', 'group')->count() }} group(s)</span>, <span>{{ $given->where('target_type', 'device')->count() }} PC(s)</span></td>
                        <td class="py-2 pr-3">{{ (int) ($reach[$p->id] ?? 0) }}</td>
                        <td class="py-2 pr-3">{{ $p->priority }}</td>
                        <td class="py-2 pr-3"><x-ui.badge :tone="$p->enabled ? 'success' : 'neutral'" :label="$p->enabled ? 'Turned on' : 'Turned off'" /></td>
                        <td class="py-2 text-right whitespace-nowrap">
                            <a class="underline" href="{{ route('admin.printing.profiles.show', ['profileId' => $p->id]) }}">Open</a>
                            @if ($can['manage'])
                                <a class="ml-2 underline" href="{{ route('admin.printing.profiles.export', ['profileId' => $p->id]) }}">Export</a>
                                <form method="post" action="{{ route('admin.printing.profiles.duplicate', ['profileId' => $p->id]) }}" class="ml-2 inline">@csrf<button class="underline" type="submit">Copy</button></form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <p class="mt-3 text-xs text-slate-500">When a PC gets several profiles, it gets all their printers. For the settings of one printer, the default printer and the PaperCut client, a profile given to the PC itself wins over one given through a group; then the higher priority wins; then the name in alphabetical order.</p>
        @endif
    </section>

    @if ($can['manage'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-profile-import>
            <h3 class="font-semibold text-slate-900">Import a print profile</h3>
            <p class="mt-1 text-sm text-slate-600">Use a profile exported from another DMS server or organisation. You see what will happen before anything is created. The imported profile starts turned off and given to nobody.</p>
            @if (is_array($importPlan))
                <div class="mt-3 rounded-xl border {{ $importPlan['errors'] === [] ? 'border-sky-200 bg-sky-50' : 'border-rose-200 bg-rose-50' }} p-4 text-sm" data-import-plan>
                    <p class="font-semibold"><span>Profile name:</span> <span translate="no">{{ $importPlan['profile_name'] }}</span></p>
                    <ul class="mt-2 space-y-1">
                        @foreach ($importPlan['printers'] as $row)
                            <li><span class="font-medium" translate="no">{{ $row['name'] }}</span>: <span>{{ $row['action'] === 'reuse' ? 'uses the existing printer' : ($row['action'] === 'create' ? 'is added as a new printer' : 'cannot be imported') }}</span>. <span class="text-slate-600">{{ $row['note'] }}</span></li>
                        @endforeach
                    </ul>
                    @foreach ($importPlan['errors'] as $error)<p class="mt-2 text-rose-900">{{ $error }}</p>@endforeach
                    <form method="post" action="{{ route('admin.printing.profiles.import') }}" class="mt-3 flex gap-2">@csrf
                        @if ($importPlan['errors'] === [])<x-ui.button variant="primary" size="sm" type="submit" name="action" value="import">Import now</x-ui.button>@endif
                        <x-ui.button size="sm" type="submit" name="action" value="cancel">Cancel</x-ui.button>
                    </form>
                </div>
            @else
                <form method="post" action="{{ route('admin.printing.profiles.import.preview') }}" enctype="multipart/form-data" class="mt-3 flex flex-wrap items-end gap-2">@csrf
                    <label class="text-xs">Print profile file (.json)<input type="file" name="file" accept=".json,application/json" required class="mt-1 block text-sm"></label>
                    <x-ui.button size="sm" type="submit">Check the file</x-ui.button>
                </form>
            @endif
        </section>
    @endif
</x-printing.page>
