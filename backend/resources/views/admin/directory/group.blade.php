<x-admin-layout title="Group" heading="Directory">
    @php $rule = $group->rule ?? ['match' => 'all', 'conditions' => []]; @endphp
    @include('admin.directory.partials.subnav', ['title' => $group->name, 'description' => 'Directory group', 'help' => ($group->kind === 'dynamic' ? 'Dynamic group: members follow the rule.' : 'Static group.').' '.$effective.($effective === 1 ? ' person' : ' people').' in total, counting nested groups.'])

    @include('partials.modern-desk.directory-kit')
    @include('partials.modern-desk.directory-group')

    <div class="space-y-6" data-dir-classic>
        @if($readOnly)
            <x-ui.alert tone="warning"><span data-readonly-note>This group comes from {{ $sourceLabel }} and is read-only here. Membership follows the source directory.</span></x-ui.alert>
        @endif
        @if($parents->isNotEmpty())<p class="text-xs text-slate-600">Also a member of: @foreach($parents as $p)<a class="text-skyline underline" href="{{ route('admin.directory.groups.show', $p->id) }}">{{ $p->name }}</a>@unless($loop->last), @endunless @endforeach</p>@endif

        @if($canManage && ! $readOnly)
            <x-ui.card title="Group details" icon="settings">
                <form method="POST" action="{{ route('admin.directory.groups.update', $group->id) }}" class="grid gap-3 md:grid-cols-2">
                    @csrf
                    <div><label class="ds-label">Name</label><input name="name" value="{{ old('name', $group->name) }}" required class="ds-input @error('name') is-invalid @enderror"><x-ui.field-error name="name" /></div>
                    <div><label class="ds-label">Description</label><input name="description" value="{{ old('description', $group->description) }}" class="ds-input"></div>
                    @if($group->kind === 'dynamic')
                        <fieldset class="md:col-span-2 rounded-lg border p-3" style="border-color: var(--ds-border)"><legend class="ds-label px-1">Rule</legend>
                            <select name="rule_match" class="ds-input"><option value="all" @selected(($rule['match'] ?? 'all') === 'all')>All of these must match</option><option value="any" @selected(($rule['match'] ?? '') === 'any')>Any of these may match</option></select>
                            @foreach(array_pad($rule['conditions'] ?? [], max(2, count($rule['conditions'] ?? [])), ['attribute' => '', 'op' => 'equals', 'value' => '']) as $c)
                                <div class="mt-2 grid gap-2 md:grid-cols-3">
                                    <select name="rule_attribute[]" class="ds-input"><option value="">(unused)</option>@foreach($ruleAttributes as $a)<option value="{{ $a }}" @selected($c['attribute'] === $a)>{{ \App\Services\Identity\DirectoryService::RULE_ATTRIBUTE_LABELS[$a] ?? $a }}</option>@endforeach</select>
                                    <select name="rule_op[]" class="ds-input">@foreach($ruleOps as $o)<option value="{{ $o }}" @selected($c['op'] === $o)>{{ str_replace('_', ' ', $o) }}</option>@endforeach</select>
                                    <input name="rule_value[]" value="{{ $c['value'] }}" class="ds-input @error('rule') is-invalid @enderror">
                                </div>
                            @endforeach
                            <x-ui.field-error name="rule" />
                        </fieldset>
                    @endif
                    <div class="md:col-span-2 flex gap-2"><x-ui.button type="submit" variant="primary" icon="check">Save</x-ui.button></div>
                </form>
            </x-ui.card>
        @endif

        <x-ui.card title="Members" icon="users">
            @php $rows = []; foreach($users as $u) { $rows[] = ['user', $u->id, $u->username.($u->display_name ? ' ('.$u->display_name.')' : ''), route('admin.directory.users.show', $u->id)]; } foreach($children as $c) { $rows[] = ['group', $c->id, 'Group: '.$c->name, route('admin.directory.groups.show', $c->id)]; } foreach($computers as $c) { $rows[] = ['computer', $c->id, 'Computer: '.$c->name, route('admin.directory.computers.index', ['q' => $c->name])]; } @endphp
            @forelse($rows as [$type, $mid, $label, $url])
                <div class="flex items-center justify-between border-b py-1 text-sm" style="border-color: var(--ds-border)">
                    <a class="text-skyline underline" href="{{ $url }}">{{ $label }}</a>
                    @if($canManage && ! $readOnly && $group->kind === 'static')
                        <form method="POST" action="{{ route('admin.directory.groups.members.remove', $group->id) }}">@csrf<input type="hidden" name="member_type" value="{{ $type }}"><input type="hidden" name="member_id" value="{{ $mid }}"><button class="text-xs text-red-700">Remove</button></form>
                    @endif
                </div>
            @empty<x-ui.empty icon="users" title="No members." />@endforelse
        </x-ui.card>

        @if($canManage && ! $readOnly && $group->kind === 'static')
            <x-ui.card title="Add members" icon="plus">
                <div class="grid gap-3 md:grid-cols-3">
                    @foreach([['user', 'Add a person', $allUsers->map(fn ($u) => [$u->id, $u->username.($u->display_name ? ' - '.$u->display_name : '')])], ['computer', 'Add a computer', $allComputers->map(fn ($c) => [$c->id, $c->name])], ['group', 'Add a group (nested)', $allGroups->map(fn ($g) => [$g->id, $g->name])]] as [$type, $label, $options])
                        <form method="POST" action="{{ route('admin.directory.groups.members.add', $group->id) }}">@csrf<input type="hidden" name="member_type" value="{{ $type }}">
                            <label class="ds-label">{{ $label }}</label>
                            <select name="member_id" required class="ds-input"><option value="">Choose...</option>@foreach($options as [$oid, $olabel])<option value="{{ $oid }}">{{ $olabel }}</option>@endforeach</select>
                            <x-ui.button type="submit" size="sm" class="mt-2">Add</x-ui.button></form>
                    @endforeach
                </div>
            </x-ui.card>
        @endif

        @if($canManage && ! $readOnly)
            <section class="ds-card" style="border-color: var(--ds-danger-bd)">
                <div class="ds-card__body flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm font-medium" style="color: var(--ds-danger-fg)">Delete this group</p>
                    <form method="POST" action="{{ route('admin.directory.groups.delete', $group->id) }}" onsubmit="return confirm('Delete this group?')">@csrf<x-ui.button type="submit" variant="danger" icon="trash-2">Delete group</x-ui.button></form>
                </div>
            </section>
        @endif
    </div>
</x-admin-layout>
