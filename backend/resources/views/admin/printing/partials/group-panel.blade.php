@php
    $canView = auth()->user()?->hasPermission('printing.view');
    $info = $info ?? ($canView ? app(\App\Services\Printing\PrintingOverview::class)->forGroup($group) : null);
@endphp
@if ($info)
<section id="printing" role="tabpanel" aria-labelledby="tab-printing" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-group-printing>
    <h2 class="text-base font-semibold text-slate-900">Printing</h2>
    @if (! $info['enabled'])<p class="mt-1 text-sm text-slate-500">Printing is turned off for this organization.</p>@endif

    <h3 class="mt-3 text-sm font-semibold text-slate-900">Printers of this group</h3>
    <div class="mt-2 divide-y divide-slate-200 rounded-xl border border-slate-200">
    @forelse ($info['printers'] as $p)
        <p class="px-3 py-2 text-sm"><a class="font-medium underline" href="{{ auth()->user()?->hasPermission('printing.manage') ? route('admin.printing.printers.edit', ['printerId' => $p->id]) : route('admin.printing.printers.index') }}"><span translate="no">{{ $p->name }}</span></a> (<span>{{ \App\Services\Printing\PrintStatusText::kind($p->kind) }}</span>)</p>
    @empty
        <p class="px-3 py-3 text-sm text-slate-500">No printers are assigned to this group.</p>
    @endforelse
    </div>
    @if ($info['printers']->isNotEmpty())
        <p class="mt-2 text-xs text-slate-500"><span>Each printer reaches the PCs of this group. Assign printers on the printer's page.</span> <span>PCs in this group:</span> <strong>{{ $info['members'] }}</strong>@if ($info['blocked'] > 0)<span>, of which</span> <strong>{{ $info['blocked'] }}</strong> <span>cannot get printers yet (agent too old or not Windows).</span>@endif</p>
    @else
        <p class="mt-2 text-xs text-slate-500">Assign printers on the printer's page.</p>
    @endif

    <div class="mt-5 border-t border-slate-200 pt-4" data-group-print-profiles>
        <h3 class="text-sm font-semibold text-slate-900">Print profiles of this group</h3>
        <div class="mt-2 divide-y divide-slate-200 rounded-xl border border-slate-200">
        @forelse ($info['profiles'] as $row)
            <div class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                <span><a class="font-medium underline" translate="no" href="{{ route('admin.printing.profiles.show', ['profileId' => $row['profile']->id]) }}">{{ $row['profile']->name }}</a> <span class="text-xs text-slate-500">(<span>priority</span> <span>{{ $row['profile']->priority }}</span>@unless ($row['profile']->enabled)<span>, turned off</span>@endunless)</span></span>
                @if (auth()->user()?->hasPermission('printing.deploy') && $row['assignment_id'] !== '')
                    <form method="post" action="{{ route('admin.printing.profiles.unassign', ['profileId' => $row['profile']->id, 'assignmentId' => $row['assignment_id']]) }}" onsubmit="return confirm('Stop giving this profile to this group?');">@csrf<x-ui.button size="sm" type="submit">Remove</x-ui.button></form>
                @endif
            </div>
        @empty
            <p class="px-3 py-3 text-sm text-slate-500">No print profile is given to this group. A print profile sets which printers the PCs get and how they print (colour, two-sided, paper, default printer).</p>
        @endforelse
        </div>
        @if (auth()->user()?->hasPermission('printing.deploy') && $info['other_profiles']->isNotEmpty())
            <form method="post" action="{{ route('admin.printing.profiles.assign-picked') }}" class="mt-3 flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 p-3" data-group-profile-assign>@csrf
                <input type="hidden" name="target_type" value="group"><input type="hidden" name="target_id" value="{{ $group->id }}">
                <label class="text-xs font-medium text-slate-600">Give a print profile<select name="profile_id" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2 text-sm" translate="no">@foreach ($info['other_profiles'] as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></label>
                @if ($info['members'] > 25)<label class="text-xs font-medium text-slate-600">Your password<input type="password" name="admin_password" autocomplete="current-password" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>@endif
                <x-ui.button variant="primary" type="submit">Give to this group</x-ui.button>
            </form>
        @endif
        @if (auth()->user()?->hasPermission('printing.manage'))
            <p class="mt-3 text-sm"><a class="underline" href="{{ route('admin.printing.profiles.create') }}">Make a new print profile</a></p>
        @endif
    </div>
    @if ($info['authority'] === 'papercut_print_deploy')
        <p class="mt-3 text-xs text-sky-900">PaperCut Print Deploy manages the printers. DMS only sends the PaperCut client settings and never adds or removes a printer.</p>
    @endif
</section>
@endif
