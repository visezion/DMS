@php
    $canView = auth()->user()?->hasPermission('printing.view');
    $info = $canView ? app(\App\Services\Printing\PrintingOverview::class)->forGroup($group) : null;
@endphp
@if ($info)
<section class="group-detail-panel rounded-2xl border border-slate-200 bg-white p-4 mb-4" data-group-printing>
    <h3 class="font-semibold text-slate-900">Printers of this group</h3>
    @if (! $info['enabled'])<p class="mt-1 text-xs text-slate-500">Printing is turned off for this organization.</p>@endif
    @forelse ($info['printers'] as $p)
        <p class="mt-1 text-sm"><a class="underline" href="{{ auth()->user()?->hasPermission('printing.manage') ? route('admin.printing.printers.edit', ['printerId' => $p->id]) : route('admin.printing.printers.index') }}"><span translate="no">{{ $p->name }}</span></a> (<span>{{ \App\Services\Printing\PrintStatusText::kind($p->kind) }}</span>)</p>
    @empty
        <p class="mt-1 text-sm text-slate-600">No printers are assigned to this group.</p>
    @endforelse
    @if ($info['printers']->isNotEmpty())
        <p class="mt-2 text-xs text-slate-500"><span>Each printer reaches the PCs of this group. Assign printers on the printer's page.</span> <span>PCs in this group:</span> <strong>{{ $info['members'] }}</strong>@if ($info['blocked'] > 0)<span>, of which</span> <strong>{{ $info['blocked'] }}</strong> <span>cannot get printers yet (agent too old or not Windows).</span>@endif</p>
    @else
        <p class="mt-2 text-xs text-slate-500">Assign printers on the printer's page.</p>
    @endif
    <div class="mt-3 border-t border-slate-200 pt-3" data-group-print-profiles>
        <h4 class="text-sm font-semibold text-slate-900">Print profiles of this group</h4>
        @forelse ($info['profiles'] as $row)
            <div class="mt-1 flex items-center justify-between gap-2 text-sm">
                <span><a class="underline" translate="no" href="{{ route('admin.printing.profiles.show', ['profileId' => $row['profile']->id]) }}">{{ $row['profile']->name }}</a> <span class="text-xs text-slate-500">(<span>priority</span> <span>{{ $row['profile']->priority }}</span>@unless ($row['profile']->enabled)<span>, turned off</span>@endunless)</span></span>
                @if (auth()->user()?->hasPermission('printing.deploy') && $row['assignment_id'] !== '')
                    <form method="post" action="{{ route('admin.printing.profiles.unassign', ['profileId' => $row['profile']->id, 'assignmentId' => $row['assignment_id']]) }}" onsubmit="return confirm('Stop giving this profile to this group?');">@csrf<button class="ds-btn ds-btn--secondary ds-btn--sm" type="submit">Remove</button></form>
                @endif
            </div>
        @empty
            <p class="mt-1 text-sm text-slate-600">No print profile is given to this group. A print profile sets which printers the PCs get and how they print (colour, two-sided, paper, default printer).</p>
        @endforelse
        @if (auth()->user()?->hasPermission('printing.deploy') && $info['other_profiles']->isNotEmpty())
            <form method="post" action="{{ route('admin.printing.profiles.assign-picked') }}" class="mt-2 flex flex-wrap items-end gap-2" data-group-profile-assign>@csrf
                <input type="hidden" name="target_type" value="group"><input type="hidden" name="target_id" value="{{ $group->id }}">
                <label class="text-xs">Give a print profile<select name="profile_id" class="mt-1 block rounded border-slate-300 text-sm" translate="no">@foreach ($info['other_profiles'] as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></label>
                @if ($info['members'] > 25)<label class="text-xs">Your password<input type="password" name="admin_password" autocomplete="current-password" class="mt-1 block rounded border-slate-300 text-sm"></label>@endif
                <x-ui.button size="sm" type="submit">Give to this group</x-ui.button>
            </form>
        @endif
        @if (auth()->user()?->hasPermission('printing.manage'))
            <p class="mt-2 text-xs"><a class="underline" href="{{ route('admin.printing.profiles.create') }}">Make a new print profile</a></p>
        @endif
    </div>
    @if ($info['authority'] === 'papercut_print_deploy')
        <p class="mt-2 text-xs text-sky-900">PaperCut Print Deploy manages the printers. DMS only sends the PaperCut client settings and never adds or removes a printer.</p>
    @endif
</section>
@endif
