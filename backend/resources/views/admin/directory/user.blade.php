<x-admin-layout title="Person" heading="Directory">
    @php $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm disabled:bg-slate-100 disabled:text-slate-600'; @endphp
    @include('admin.directory.partials.subnav', ['title' => ($person->display_name ?: $person->username), 'description' => 'Directory person', 'help' => 'State: '.$person->state.($person->state_changed_at ? ' since '.$person->state_changed_at->format('Y-m-d H:i') : '')])

    @if($readOnly)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 mb-4 text-sm text-amber-900" data-readonly-note>
            This person comes from {{ $sourceLabel }} and is read-only here. Change it in the source directory; the next sync updates DMS.
            @if($person->last_synced_at)<span class="block text-xs mt-1">Last synchronised {{ $person->last_synced_at->diffForHumans() }}.</span>@endif
            @if($person->missing_syncs > 0)<span class="block text-xs mt-1">Not found in the directory for {{ $person->missing_syncs }} sync(s) in a row.</span>@endif
        </div>
        @php
            $attrs = $person->custom_attributes ?? [];
            $dmsKeys = collect($attrs)->filter(fn ($v, $k) => str_starts_with((string) $k, 'dms.'));
            $dirAttrs = collect($attrs)->reject(fn ($v, $k) => str_starts_with((string) $k, 'dms.'));
        @endphp
        @if($dmsKeys->isNotEmpty() || $dirAttrs->isNotEmpty())
            <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 text-sm" data-directory-attributes>
                <h3 class="font-semibold mb-2">From the directory</h3>
                <ul class="space-y-1 text-slate-700">
                    @if(($dmsKeys['dms.disabled_reason'] ?? null) === 'locked')<li class="text-rose-700">Locked by an administrator in the directory, so DMS treats this person as disabled.</li>@endif
                    @if(($dmsKeys['dms.disabled_reason'] ?? null) === 'expired')<li class="text-rose-700">The account has expired in the directory, so DMS treats this person as disabled.</li>@endif
                    @if(($dmsKeys['dms.lock'] ?? null) === 'lockout')<li class="text-amber-700">Temporarily locked out after wrong passwords. This ends by itself; DMS does not disable the person for it.</li>@endif
                    @if(isset($dmsKeys['dms.expires_at']))<li>Account expires: <span translate="no">{{ \Illuminate\Support\Carbon::parse($dmsKeys['dms.expires_at'])->format('Y-m-d H:i') }}</span> UTC</li>@endif
                </ul>
                @if($dirAttrs->isNotEmpty())
                    <dl class="mt-2 grid gap-x-4 gap-y-1 md:grid-cols-[max-content_1fr] text-xs">
                        @foreach($dirAttrs as $k => $v)<dt class="text-slate-500" translate="no">{{ $k }}</dt><dd class="text-slate-800" translate="no">{{ $v }}</dd>@endforeach
                    </dl>
                    <p class="text-xs text-slate-500 mt-2">Use these in dynamic groups and role rules as attr.&lt;name&gt;.</p>
                @endif
            </div>
        @endif
    @endif

    <form method="POST" action="{{ route('admin.directory.users.update', $person->id) }}" class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 grid gap-3 md:grid-cols-2">
        @csrf
        <div><label class="text-xs uppercase text-slate-500">User name</label><input name="username" value="{{ old('username', $person->username) }}" @disabled($readOnly || !$canManage) class="{{ $inputClass }}"></div>
        <div><label class="text-xs uppercase text-slate-500">Full name</label><input name="display_name" value="{{ old('display_name', $person->display_name) }}" @disabled($readOnly || !$canManage) class="{{ $inputClass }}"></div>
        <div><label class="text-xs uppercase text-slate-500">Email</label><input name="email" value="{{ old('email', $person->email) }}" @disabled($readOnly || !$canManage) class="{{ $inputClass }}"></div>
        <div><label class="text-xs uppercase text-slate-500">Employee id</label><input name="employee_id" value="{{ old('employee_id', $person->employee_id) }}" @disabled($readOnly || !$canManage) class="{{ $inputClass }}"></div>
        <div><label class="text-xs uppercase text-slate-500">Department</label><input name="department" value="{{ old('department', $person->department) }}" @disabled($readOnly || !$canManage) class="{{ $inputClass }}"></div>
        <div><label class="text-xs uppercase text-slate-500">Job title</label><input name="title" value="{{ old('title', $person->title) }}" @disabled($readOnly || !$canManage) class="{{ $inputClass }}"></div>
        <div><label class="text-xs uppercase text-slate-500">Location</label><input name="location" value="{{ old('location', $person->location) }}" @disabled($readOnly || !$canManage) class="{{ $inputClass }}"></div>
        <div><label class="text-xs uppercase text-slate-500">Unit</label>
            @if($readOnly)<input value="{{ $ouPath }}" disabled class="{{ $inputClass }}">
            @else<select name="ou_id" @disabled(!$canManage) class="{{ $inputClass }}"><option value="">(none)</option>@foreach($ous as $ou)<option value="{{ $ou->id }}" @selected(old('ou_id', $person->ou_id) === $ou->id)>{{ $ou->path }}</option>@endforeach</select>@endif</div>
        @unless($readOnly)
            <div class="md:col-span-2"><label class="text-xs uppercase text-slate-500">More details (one "name = value" per line, for example cost-centre = 4711)</label>
                <textarea name="custom_attributes" rows="3" @disabled(!$canManage) class="{{ $inputClass }}">{{ old('custom_attributes', collect($person->custom_attributes ?? [])->map(fn ($v, $k) => $k.' = '.$v)->implode("\n")) }}</textarea>
                @error('custom_attributes')<p class="mt-1 text-xs text-red-700" role="alert">{{ $message }} <span translate="no">{{ session('custom_attribute_lines') }}</span></p>@enderror</div>
        @endunless
        <div class="md:col-span-2"><label class="text-xs uppercase text-slate-500">Linked console administrator account (optional)</label>
            <select name="console_user_id" @disabled(!$canManage) class="{{ $inputClass }}"><option value="">(not an administrator)</option>
                @foreach($consoleUsers as $cu)<option value="{{ $cu->id }}" @selected((int) old('console_user_id', $person->console_user_id) === $cu->id)>{{ $cu->name }} - {{ $cu->email }}</option>@endforeach</select></div>
        @if($canManage)<div class="md:col-span-2"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Save</button></div>@endif
    </form>

    @if($canManage && ! $readOnly)
        <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4">
            <h3 class="font-semibold mb-2">Status</h3>
            <p class="text-xs text-slate-600 mb-3">Suspended: temporarily blocked. Disabled: left or no longer allowed. Deleted: kept as a record, hidden from lists.</p>
            <div class="flex flex-wrap gap-2">
                @foreach(['active' => 'Make active', 'suspended' => 'Suspend', 'disabled' => 'Disable', 'deleted' => 'Mark deleted'] as $state => $label)
                    @continue($person->state === $state)
                    <form method="POST" action="{{ route('admin.directory.users.state', $person->id) }}" @if($state === 'deleted') onsubmit="return confirm('Mark this person as deleted?')" @endif>@csrf<input type="hidden" name="state" value="{{ $state }}"><button class="rounded px-3 py-1 text-xs {{ $state === 'active' ? 'bg-skyline text-white' : 'bg-slate-100 text-slate-800' }}">{{ $label }}</button></form>
                @endforeach
            </div>
        </div>
    @endif

    <div class="rounded-2xl bg-white border border-slate-200 p-4">
        <h3 class="font-semibold mb-2">Groups</h3>
        <p class="text-xs text-slate-600 mb-2">Including groups this person is in because a group they belong to sits inside another group.</p>
        @forelse($groups as $g)<a class="inline-block mr-2 mb-1 rounded bg-slate-100 px-2 py-1 text-xs text-skyline underline" href="{{ route('admin.directory.groups.show', $g->id) }}">{{ $g->name }}</a>@empty<p class="text-sm text-slate-600">Not in any group.</p>@endforelse
    </div>
</x-admin-layout>
