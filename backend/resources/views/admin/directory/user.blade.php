<x-admin-layout title="Person" heading="Directory">
    @php
        $stateTone = ['active' => 'success', 'suspended' => 'warning', 'disabled' => 'neutral', 'deleted' => 'danger'][$person->state] ?? 'neutral';
    @endphp
    @include('admin.directory.partials.subnav', ['title' => ($person->display_name ?: $person->username), 'description' => 'Directory person', 'help' => 'State: '.$person->state.($person->state_changed_at ? ' since '.$person->state_changed_at->format('Y-m-d H:i') : '')])
    @include('partials.modern-desk.directory-kit')
    @include('partials.modern-desk.directory-user')

    <div class="space-y-6" data-dir-classic>
        <x-ui.hero :tone="$stateTone" icon="user" :title="$person->username" dataTitle>
            <div class="flex flex-wrap items-center gap-2">
                <span class="ds-chip font-semibold" translate="no">{{ $person->username }}</span>
                <x-ui.badge :tone="$stateTone" :label="ucfirst($person->state)" />
                <span class="ds-chip">{{ $readOnly ? $sourceLabel : 'DMS' }}</span>
                @if($person->email)<span class="ds-chip" translate="no">{{ $person->email }}</span>@endif
            </div>
        </x-ui.hero>

        @if($readOnly)
            <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" data-readonly-note>
                This person comes from {{ $sourceLabel }} and is read-only here. Change it in the source directory; the next sync updates DMS.
                @if($person->last_synced_at)<span class="block text-xs mt-1">Last synchronized {{ $person->last_synced_at->diffForHumans() }}.</span>@endif
                @if($person->missing_syncs > 0)<span class="block text-xs mt-1">Not found in the directory for {{ $person->missing_syncs }} sync(s) in a row.</span>@endif
            </div>
            @php
                $attrs = $person->custom_attributes ?? [];
                $dmsKeys = collect($attrs)->filter(fn ($v, $k) => str_starts_with((string) $k, 'dms.'));
                $dirAttrs = collect($attrs)->reject(fn ($v, $k) => str_starts_with((string) $k, 'dms.'));
            @endphp
            @if($dmsKeys->isNotEmpty() || $dirAttrs->isNotEmpty())
                <x-ui.card title="From the directory" icon="server" data-directory-attributes>
                    <ul class="space-y-1 text-sm text-slate-700">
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
                </x-ui.card>
            @endif
        @endif

        <x-ui.card title="Details" icon="contact">
            <form method="POST" action="{{ route('admin.directory.users.update', $person->id) }}" class="grid gap-3 md:grid-cols-2">
                @csrf
                <div><label class="ds-label">User name</label><input name="username" value="{{ old('username', $person->username) }}" @disabled($readOnly || !$canManage) class="ds-input"></div>
                <div><label class="ds-label">Full name</label><input name="display_name" value="{{ old('display_name', $person->display_name) }}" @disabled($readOnly || !$canManage) class="ds-input"></div>
                <div><label class="ds-label">Email</label><input name="email" value="{{ old('email', $person->email) }}" @disabled($readOnly || !$canManage) class="ds-input"></div>
                <div><label class="ds-label">Employee id</label><input name="employee_id" value="{{ old('employee_id', $person->employee_id) }}" @disabled($readOnly || !$canManage) class="ds-input"></div>
                <div><label class="ds-label">Department</label><input name="department" value="{{ old('department', $person->department) }}" @disabled($readOnly || !$canManage) class="ds-input"></div>
                <div><label class="ds-label">Job title</label><input name="title" value="{{ old('title', $person->title) }}" @disabled($readOnly || !$canManage) class="ds-input"></div>
                <div><label class="ds-label">Location</label><input name="location" value="{{ old('location', $person->location) }}" @disabled($readOnly || !$canManage) class="ds-input"></div>
                <div><label class="ds-label">Unit</label>
                    @if($readOnly)<input value="{{ $ouPath }}" disabled class="ds-input">
                    @else<select name="ou_id" @disabled(!$canManage) class="ds-input"><option value="">(none)</option>@foreach($ous as $ou)<option value="{{ $ou->id }}" @selected(old('ou_id', $person->ou_id) === $ou->id)>{{ $ou->path }}</option>@endforeach</select>@endif</div>
                @unless($readOnly)
                    <div class="md:col-span-2"><label class="ds-label">More details (one "name = value" per line, for example cost-center = 4711)</label>
                        <textarea name="custom_attributes" rows="3" @disabled(!$canManage) class="ds-input">{{ old('custom_attributes', collect($person->custom_attributes ?? [])->map(fn ($v, $k) => $k.' = '.$v)->implode("\n")) }}</textarea>
                        @error('custom_attributes')<p class="mt-1 text-xs text-red-700" role="alert">{{ $message }} <span translate="no">{{ session('custom_attribute_lines') }}</span></p>@enderror</div>
                @endunless
                <div class="md:col-span-2"><label class="ds-label">Linked console administrator account (optional)</label>
                    <select name="console_user_id" @disabled(!$canManage) class="ds-input"><option value="">(not an administrator)</option>
                        @foreach($consoleUsers as $cu)<option value="{{ $cu->id }}" @selected((int) old('console_user_id', $person->console_user_id) === $cu->id)>{{ $cu->name }} - {{ $cu->email }}</option>@endforeach</select></div>
                @if($canManage)<div class="md:col-span-2"><x-ui.button type="submit" variant="primary" icon="check">Save</x-ui.button></div>@endif
            </form>
        </x-ui.card>

        <x-ui.card title="Groups" icon="users-round">
            <p class="text-xs text-slate-600 mb-2">Including groups this person is in because a group they belong to sits inside another group.</p>
            @forelse($groups as $g)<a class="ds-chip mr-1 mb-1" href="{{ route('admin.directory.groups.show', $g->id) }}">{{ $g->name }}</a>@empty<x-ui.empty icon="users-round" title="Not in any group." />@endforelse
        </x-ui.card>

        @if($canManage && ! $readOnly)
            <section class="ds-card" style="border-color: var(--ds-danger-bd)">
                <div class="ds-card__header"><div class="min-w-0"><h2 class="ds-card__title"><x-icon name="shield-alert" :size="16" /><span>Status</span></h2>
                    <p class="ds-card__desc">Suspended: temporarily blocked. Disabled: left or no longer allowed. Deleted: kept as a record, hidden from lists.</p></div></div>
                <div class="ds-card__body flex flex-wrap gap-2">
                    @foreach(['active' => 'Make active', 'suspended' => 'Suspend', 'disabled' => 'Disable', 'deleted' => 'Mark deleted'] as $state => $label)
                        @continue($person->state === $state)
                        <form method="POST" action="{{ route('admin.directory.users.state', $person->id) }}" @if($state === 'deleted') onsubmit="return confirm('Mark this person as deleted?')" @endif>@csrf<input type="hidden" name="state" value="{{ $state }}"><x-ui.button type="submit" :variant="$state === 'active' ? 'primary' : ($state === 'deleted' ? 'danger' : 'secondary')" size="sm">{{ $label }}</x-ui.button></form>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
</x-admin-layout>
