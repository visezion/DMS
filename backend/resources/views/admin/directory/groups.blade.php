<x-admin-layout title="Groups" heading="Directory">
    @php $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm'; @endphp
    @include('admin.directory.partials.subnav', ['title' => 'Groups', 'description' => 'Static and dynamic groups', 'help' => 'A static group has the members you add (people, computers or other groups). A dynamic group fills itself from a rule, for example "department equals Science".'])

    <form method="GET" class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 flex gap-2" role="search">
        <input name="q" value="{{ $q }}" placeholder="Search groups" class="{{ $inputClass }}" aria-label="Search groups"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Search</button>
    </form>

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 overflow-x-auto">
        <table class="w-full text-sm"><thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">Group</th><th class="pr-3">Type</th><th class="pr-3">Members</th><th>From</th></tr></thead><tbody>
        @forelse($groups as $g)
            <tr class="border-t border-slate-100"><td class="py-2 pr-3"><a class="text-skyline underline" href="{{ route('admin.directory.groups.show', $g->id) }}">{{ $g->name }}</a></td>
                <td class="pr-3">{{ $g->kind === 'dynamic' ? 'Dynamic (rule)' : 'Static' }}</td><td class="pr-3">{{ $counts[$g->id] ?? 0 }}</td><td class="text-xs text-slate-600">{{ $g->source === 'local' ? 'DMS' : 'Directory server' }}</td></tr>
        @empty<tr><td colspan="4" class="py-4 text-slate-600">No groups yet.</td></tr>@endforelse
        </tbody></table>
        <div class="mt-3">{{ $groups->links() }}</div>
    </div>

    @if($canManage)
        <form method="POST" action="{{ route('admin.directory.groups.store') }}" class="rounded-2xl bg-white border border-slate-200 p-4 grid gap-3 md:grid-cols-2">
            @csrf
            <h3 class="font-semibold md:col-span-2">New group</h3>
            <div><label class="text-xs uppercase text-slate-500">Name *</label><input name="name" value="{{ old('name') }}" required maxlength="190" class="{{ $inputClass }} @error('name') is-invalid @enderror"><x-ui.field-error name="name" /></div>
            <div><label class="text-xs uppercase text-slate-500">Type</label><select name="kind" class="{{ $inputClass }}"><option value="static" @selected(old('kind') !== 'dynamic')>Static (I choose the members)</option><option value="dynamic" @selected(old('kind') === 'dynamic')>Dynamic (a rule chooses the members)</option></select></div>
            <div class="md:col-span-2"><label class="text-xs uppercase text-slate-500">Description</label><input name="description" value="{{ old('description') }}" maxlength="500" class="{{ $inputClass }} @error('description') is-invalid @enderror"><x-ui.field-error name="description" /></div>
            <fieldset class="md:col-span-2 border border-slate-200 rounded p-3"><legend class="text-xs uppercase text-slate-500 px-1">Rule (dynamic groups only)</legend>
                <select name="rule_match" class="rounded border border-slate-300 px-2 py-1 text-sm"><option value="all">All of these must match</option><option value="any">Any of these may match</option></select>
                @for($i = 0; $i < 2; $i++)
                    <div class="mt-2 grid gap-2 md:grid-cols-3">
                        <select name="rule_attribute[]" class="rounded border border-slate-300 px-2 py-1 text-sm"><option value="">(unused)</option>@foreach($ruleAttributes as $a)<option value="{{ $a }}">{{ \App\Services\Identity\DirectoryService::RULE_ATTRIBUTE_LABELS[$a] ?? $a }}</option>@endforeach</select>
                        <select name="rule_op[]" class="rounded border border-slate-300 px-2 py-1 text-sm">@foreach($ruleOps as $o)<option value="{{ $o }}">{{ str_replace('_', ' ', $o) }}</option>@endforeach</select>
                        <input name="rule_value[]" placeholder="value" class="rounded border border-slate-300 px-2 py-1 text-sm @error('rule') is-invalid @enderror">
                    </div>
                @endfor
                <x-ui.field-error name="rule" />
            </fieldset>
            <div class="md:col-span-2"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Create group</button></div>
        </form>
    @endif
</x-admin-layout>
