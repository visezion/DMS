<x-admin-layout title="Groups" heading="Directory">
    @include('admin.directory.partials.subnav', ['title' => 'Groups', 'description' => 'Static and dynamic groups', 'help' => 'A static group has the members you add (people, computers or other groups). A dynamic group fills itself from a rule, for example "department equals Science".'])
    @include('partials.modern-desk.directory-kit')
    @include('partials.modern-desk.directory-groups')

    <div class="space-y-6" data-dir-classic>
        <x-ui.card>
            <form method="GET" class="flex flex-wrap gap-2" role="search">
                <input name="q" value="{{ $q }}" placeholder="Search groups" class="ds-input" aria-label="Search groups">
                <x-ui.button type="submit" variant="primary" icon="search">Search</x-ui.button>
            </form>
        </x-ui.card>

        <x-ui.card title="Groups" icon="users-round" flush>
            @if($groups->count() === 0)
                <x-ui.empty icon="users-round" title="No groups yet." text="Create a group below. A static group has the members you add; a dynamic group fills itself from a rule." />
            @else
                <div class="ds-table-wrap">
                    <table class="ds-table"><thead><tr><th>Group</th><th>Type</th><th>Members</th><th>From</th></tr></thead><tbody>
                    @foreach($groups as $g)
                        <tr><td><a class="text-skyline underline" href="{{ route('admin.directory.groups.show', $g->id) }}">{{ $g->name }}</a></td>
                            <td>{{ $g->kind === 'dynamic' ? 'Dynamic (rule)' : 'Static' }}</td><td>{{ $counts[$g->id] ?? 0 }}</td><td class="text-xs text-slate-600">{{ $g->source === 'local' ? 'DMS' : 'Directory server' }}</td></tr>
                    @endforeach
                    </tbody></table>
                </div>
                <div class="p-4">{{ $groups->links() }}</div>
            @endif
        </x-ui.card>

        @if($canManage)
            <x-ui.card title="New group" icon="plus">
                <form method="POST" action="{{ route('admin.directory.groups.store') }}" class="grid gap-4 md:grid-cols-2">
                    @csrf
                    <div><label class="ds-label">Name *</label><input name="name" value="{{ old('name') }}" required maxlength="190" class="ds-input @error('name') is-invalid @enderror"><x-ui.field-error name="name" /></div>
                    <div><label class="ds-label">Type</label><select name="kind" class="ds-input"><option value="static" @selected(old('kind') !== 'dynamic')>Static (I choose the members)</option><option value="dynamic" @selected(old('kind') === 'dynamic')>Dynamic (a rule chooses the members)</option></select></div>
                    <div class="md:col-span-2"><label class="ds-label">Description</label><input name="description" value="{{ old('description') }}" maxlength="500" class="ds-input @error('description') is-invalid @enderror"><x-ui.field-error name="description" /></div>
                    <fieldset class="md:col-span-2 rounded-lg border p-3" style="border-color: var(--ds-border)"><legend class="ds-label px-1">Rule (dynamic groups only)</legend>
                        <select name="rule_match" class="ds-input"><option value="all">All of these must match</option><option value="any">Any of these may match</option></select>
                        @for($i = 0; $i < 2; $i++)
                            <div class="mt-2 grid gap-2 md:grid-cols-3">
                                <select name="rule_attribute[]" class="ds-input"><option value="">(unused)</option>@foreach($ruleAttributes as $a)<option value="{{ $a }}">{{ \App\Services\Identity\DirectoryService::RULE_ATTRIBUTE_LABELS[$a] ?? $a }}</option>@endforeach</select>
                                <select name="rule_op[]" class="ds-input">@foreach($ruleOps as $o)<option value="{{ $o }}">{{ str_replace('_', ' ', $o) }}</option>@endforeach</select>
                                <input name="rule_value[]" placeholder="value" class="ds-input @error('rule') is-invalid @enderror">
                            </div>
                        @endfor
                        <x-ui.field-error name="rule" />
                    </fieldset>
                    <div class="md:col-span-2"><x-ui.button type="submit" variant="primary" icon="plus">Create group</x-ui.button></div>
                </form>
            </x-ui.card>
        @endif
    </div>
</x-admin-layout>
