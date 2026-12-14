<x-admin-layout title="Group" heading="Directory">
    @php $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm disabled:bg-slate-100'; $rule = $group->rule ?? ['match' => 'all', 'conditions' => []]; @endphp
    @include('admin.directory.partials.subnav', ['title' => $group->name, 'description' => 'Directory group', 'help' => ($group->kind === 'dynamic' ? 'Dynamic group: members follow the rule.' : 'Static group.').' '.$effective.' person(s) in total, counting nested groups.'])

    @if($readOnly)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 mb-4 text-sm text-amber-900" data-readonly-note>This group comes from {{ $sourceLabel }} and is read-only here. Membership follows the source directory.</div>
    @endif
    @if($parents->isNotEmpty())<p class="text-xs text-slate-600 mb-2">Also a member of: @foreach($parents as $p)<a class="text-skyline underline" href="{{ route('admin.directory.groups.show', $p->id) }}">{{ $p->name }}</a>@unless($loop->last), @endunless @endforeach</p>@endif

    @if($canManage && ! $readOnly)
        <form method="POST" action="{{ route('admin.directory.groups.update', $group->id) }}" class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 grid gap-3 md:grid-cols-2">
            @csrf
            <div><label class="text-xs uppercase text-slate-500">Name</label><input name="name" value="{{ old('name', $group->name) }}" required class="{{ $inputClass }} @error('name') is-invalid @enderror"><x-ui.field-error name="name" /></div>
            <div><label class="text-xs uppercase text-slate-500">Description</label><input name="description" value="{{ old('description', $group->description) }}" class="{{ $inputClass }}"></div>
            @if($group->kind === 'dynamic')
                <fieldset class="md:col-span-2 border border-slate-200 rounded p-3"><legend class="text-xs uppercase text-slate-500 px-1">Rule</legend>
                    <select name="rule_match" class="rounded border border-slate-300 px-2 py-1 text-sm"><option value="all" @selected(($rule['match'] ?? 'all') === 'all')>All of these must match</option><option value="any" @selected(($rule['match'] ?? '') === 'any')>Any of these may match</option></select>
                    @foreach(array_pad($rule['conditions'] ?? [], max(2, count($rule['conditions'] ?? [])), ['attribute' => '', 'op' => 'equals', 'value' => '']) as $c)
                        <div class="mt-2 grid gap-2 md:grid-cols-3">
                            <select name="rule_attribute[]" class="rounded border border-slate-300 px-2 py-1 text-sm"><option value="">(unused)</option>@foreach($ruleAttributes as $a)<option value="{{ $a }}" @selected($c['attribute'] === $a)>{{ \App\Services\Identity\DirectoryService::RULE_ATTRIBUTE_LABELS[$a] ?? $a }}</option>@endforeach</select>
                            <select name="rule_op[]" class="rounded border border-slate-300 px-2 py-1 text-sm">@foreach($ruleOps as $o)<option value="{{ $o }}" @selected($c['op'] === $o)>{{ str_replace('_', ' ', $o) }}</option>@endforeach</select>
                            <input name="rule_value[]" value="{{ $c['value'] }}" class="rounded border border-slate-300 px-2 py-1 text-sm @error('rule') is-invalid @enderror">
                        </div>
                    @endforeach
                    <x-ui.field-error name="rule" />
                </fieldset>
            @endif
            <div class="md:col-span-2 flex gap-2"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Save</button></div>
        </form>
    @endif

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4">
        <h3 class="font-semibold mb-2">Members</h3>
        @php $rows = []; foreach($users as $u) { $rows[] = ['user', $u->id, $u->username.($u->display_name ? ' ('.$u->display_name.')' : ''), route('admin.directory.users.show', $u->id)]; } foreach($children as $c) { $rows[] = ['group', $c->id, 'Group: '.$c->name, route('admin.directory.groups.show', $c->id)]; } foreach($computers as $c) { $rows[] = ['computer', $c->id, 'Computer: '.$c->name, route('admin.directory.computers.index', ['q' => $c->name])]; } @endphp
        @forelse($rows as [$type, $mid, $label, $url])
            <div class="flex items-center justify-between border-b border-slate-100 py-1 text-sm">
                <a class="text-skyline underline" href="{{ $url }}">{{ $label }}</a>
                @if($canManage && ! $readOnly && $group->kind === 'static')
                    <form method="POST" action="{{ route('admin.directory.groups.members.remove', $group->id) }}">@csrf<input type="hidden" name="member_type" value="{{ $type }}"><input type="hidden" name="member_id" value="{{ $mid }}"><button class="text-xs text-red-700">Remove</button></form>
                @endif
            </div>
        @empty<p class="text-sm text-slate-600">No members.</p>@endforelse
    </div>

    @if($canManage && ! $readOnly && $group->kind === 'static')
        <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 grid gap-3 md:grid-cols-3">
            @foreach([['user', 'Add a person', $allUsers->map(fn ($u) => [$u->id, $u->username.($u->display_name ? ' - '.$u->display_name : '')])], ['computer', 'Add a computer', $allComputers->map(fn ($c) => [$c->id, $c->name])], ['group', 'Add a group (nested)', $allGroups->map(fn ($g) => [$g->id, $g->name])]] as [$type, $label, $options])
                <form method="POST" action="{{ route('admin.directory.groups.members.add', $group->id) }}">@csrf<input type="hidden" name="member_type" value="{{ $type }}">
                    <label class="text-xs uppercase text-slate-500">{{ $label }}</label>
                    <select name="member_id" required class="{{ $inputClass }}"><option value="">Choose...</option>@foreach($options as [$oid, $olabel])<option value="{{ $oid }}">{{ $olabel }}</option>@endforeach</select>
                    <button class="mt-2 rounded bg-slate-100 text-slate-800 px-3 py-1 text-xs">Add</button></form>
            @endforeach
        </div>
    @endif

    @if($canManage && ! $readOnly)
        <form method="POST" action="{{ route('admin.directory.groups.delete', $group->id) }}" onsubmit="return confirm('Delete this group?')">@csrf<button class="rounded bg-red-50 text-red-700 px-3 py-2 text-xs">Delete group</button></form>
    @endif
</x-admin-layout>
