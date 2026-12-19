{{--
    Modern view, Directory > People: the "Contacts" list. A search pill, a segmented status filter, contacts grouped by first letter
    (the page is already sorted by user name) with avatar rows, and the add-person and unit forms as glass sheets. Reads the same
    variables as the classic page ($users, $filters, $ouPaths, $ous, $canManage). Shown only in the modern view (.mu-only).
--}}
@php
    $muStateTone = ['active' => 'success', 'suspended' => 'warning', 'disabled' => 'neutral', 'deleted' => 'danger'];
    $muStates = ['live' => 'All except deleted', 'active' => 'Active', 'suspended' => 'Suspended', 'disabled' => 'Disabled', 'deleted' => 'Deleted', 'all' => 'Everything'];
    $muKeep = fn (array $over) => route('admin.directory.users.index', array_filter(array_merge(['q' => $filters['q'], 'state' => $filters['state'], 'source' => $filters['source'], 'ou' => $filters['ou'] ?? ''], $over), fn ($v) => $v !== '' && $v !== null));
    $muInitials = function ($u): string {
        $words = preg_split('/[\s._@-]+/u', trim((string) ($u->display_name ?: $u->username)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = '';
        foreach (array_slice($words, 0, 2) as $w) { $out .= mb_strtoupper(mb_substr($w, 0, 1)); }

        return $out !== '' ? $out : '?';
    };
    $muLetters = $users->getCollection()->groupBy(fn ($u) => preg_match('/^\p{L}/u', (string) $u->username) ? mb_strtoupper(mb_substr($u->username, 0, 1)) : '#');
@endphp
<section class="mu-only mud mud-contacts" data-mud="users" aria-label="People">
    <div class="mud-head mud-rise">
        <div>
            <p class="mud-eyebrow">Directory</p>
            <h1 class="mud-title">People</h1>
            <p class="mud-sub">End users of your organization</p>
        </div>
        <div class="mud-actions">
            @if ($canManage)
                <a class="mud-btn mud-btn--primary" href="#mud-add-person" data-mud-open="mud-add-person"><x-icon name="plus" :size="16" /> <span>Add person</span></a>
                <a class="mud-btn" href="{{ route('admin.directory.users.import') }}"><x-icon name="upload" :size="16" /> <span>Import from CSV</span></a>
            @endif
            <a class="mud-btn" href="{{ route('admin.directory.users.export') }}"><x-icon name="download" :size="16" /> <span>Export CSV</span></a>
        </div>
    </div>

    <form method="GET" class="mud-search mu-lg mud-rise" style="--i:1" role="search">
        <x-icon name="search" :size="18" />
        <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Name, user name, email, employee id, department" aria-label="Search">
        <input type="hidden" name="state" value="{{ $filters['state'] }}">
        @if ($filters['source'] !== '')<input type="hidden" name="source" value="{{ $filters['source'] }}">@endif
        @if (! empty($filters['ou']))<input type="hidden" name="ou" value="{{ $filters['ou'] }}">@endif
        <button class="mud-btn mud-btn--primary mud-btn--sm" type="submit">Search</button>
    </form>

    <div class="mud-filters mud-rise" style="--i:2">
        <nav class="mud-seg" aria-label="Status">
            @foreach ($muStates as $v => $l)<a href="{{ $muKeep(['state' => $v]) }}" class="{{ $filters['state'] === $v ? 'is-on' : '' }}" @if ($filters['state'] === $v) aria-current="true" @endif>{{ $l }}</a>@endforeach
        </nav>
        <nav class="mud-seg" aria-label="Where from">
            <a href="{{ $muKeep(['source' => '']) }}" class="{{ $filters['source'] === '' ? 'is-on' : '' }}">Anywhere</a>
            <a href="{{ $muKeep(['source' => 'local']) }}" class="{{ $filters['source'] === 'local' ? 'is-on' : '' }}">Added in DMS</a>
            <a href="{{ $muKeep(['source' => 'directory']) }}" class="{{ $filters['source'] === 'directory' ? 'is-on' : '' }}">From a directory server</a>
        </nav>
        @if (! empty($filters['ou']))
            <a class="mud-chip" href="{{ $muKeep(['ou' => '']) }}" data-tone="neutral">{{ $ouPaths[$filters['ou']] ?? '' }} <x-icon name="x" :size="13" /></a>
        @endif
    </div>

    <div class="mud-contacts__grid">
        <div class="mud-contacts__list">
            @if ($users->count() === 0)
                <div class="mu-lg mud-glass mud-rise" style="--i:3"><div class="mud-empty">
                    <x-icon name="users" :size="34" />
                    @php $muFiltered = trim((string) $filters['q']) !== '' || ($filters['state'] ?? 'live') !== 'live' || ($filters['source'] ?? '') !== '' || ($filters['ou'] ?? '') !== ''; @endphp
                    @if ($muFiltered)
                        <h3>Nothing matches your search.</h3>
                        <p><a href="{{ url()->current() }}">Clear the search</a></p>
                    @else
                        <h3>No people found.</h3>
                        <p>Add a person below, or import people from a CSV file.</p>
                    @endif
                    @if ($canManage && ! $muFiltered)<a class="mud-btn mud-btn--primary mud-btn--sm" href="{{ route('admin.directory.users.import') }}"><x-icon name="upload" :size="15" /> <span>Import from CSV</span></a>@endif
                </div></div>
            @else
                @php $muN = 0; @endphp
                @foreach ($muLetters as $letter => $group)
                    <p class="mud-letter" translate="no">{{ $letter }}</p>
                    <ul class="mud-group mu-lg">
                        @foreach ($group as $u)
                            @php $muN++; @endphp
                            <li class="mud-rise" style="--i: {{ min($muN, 12) }}">
                                <a class="mud-contact" href="{{ route('admin.directory.users.show', $u->id) }}">
                                    <span class="mud-av" translate="no">{{ $muInitials($u) }}</span>
                                    <span class="mud-row__main">
                                        <strong translate="no">{{ $u->display_name ?: $u->username }}</strong>
                                        <small><span translate="no">{{ $u->username }}</span>@if ($u->department) · <span translate="no">{{ $u->department }}</span>@endif @if (($ouPaths[$u->ou_id] ?? '') !== '') · <span translate="no">{{ $ouPaths[$u->ou_id] }}</span>@endif</small>
                                    </span>
                                    <span class="mud-contact__src">{{ $u->source === 'local' ? 'DMS' : 'Directory server' }}</span>
                                    <span class="mud-chip" data-tone="{{ $muStateTone[$u->state] ?? 'neutral' }}">{{ ucfirst($u->state) }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endforeach
                <div class="mud-pager">{{ $users->links() }}</div>
            @endif
        </div>

        @if ($canManage)
            <aside class="mud-contacts__side">
                <details class="mud-sheet mud-rise" style="--i:3" id="mud-add-person" @if ($errors->hasAny(['username', 'display_name', 'email', 'employee_id', 'department', 'title', 'location'])) open @endif>
                    <summary class="mud-btn" style="width:100%"><x-icon name="plus" :size="16" /> <span>Add a person</span></summary>
                    <form method="POST" action="{{ route('admin.directory.users.store') }}" class="mud-sheet__body mu-lg mud-glass mud-form">
                        @csrf
                        <label class="mud-field">User name *<input name="username" value="{{ old('username') }}" required maxlength="190">@error('username')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field">Full name<input name="display_name" value="{{ old('display_name') }}" maxlength="255">@error('display_name')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field">Email<input name="email" value="{{ old('email') }}" type="email" maxlength="255">@error('email')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field">Employee id<input name="employee_id" value="{{ old('employee_id') }}" maxlength="120">@error('employee_id')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field">Department<input name="department" value="{{ old('department') }}" maxlength="190">@error('department')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field">Job title<input name="title" value="{{ old('title') }}" maxlength="190">@error('title')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field">Location<input name="location" value="{{ old('location') }}" maxlength="190">@error('location')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field">Unit<select name="ou_id"><option value="">(none)</option>@foreach ($ous as $ou)<option value="{{ $ou->id }}" @selected(old('ou_id') === $ou->id)>{{ $ou->path }}</option>@endforeach</select></label>
                        <div class="mud-wide mud-actions"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="plus" :size="16" /> <span>Add person</span></button>
                            <a class="mud-btn" href="{{ route('admin.directory.users.import') }}"><x-icon name="upload" :size="16" /> <span>Import from CSV</span></a></div>
                    </form>
                </details>

                <details class="mud-sheet mud-rise" style="--i:4" @if ($errors->hasAny(['name', 'parent_id'])) open @endif>
                    <summary class="mud-btn" style="width:100%"><x-icon name="layers" :size="16" /> <span>Units</span></summary>
                    <div class="mud-sheet__body mu-lg mud-glass">
                        <p class="mud-hint">Units are folders for people, groups and computers, for example by site or lab. They can be nested.</p>
                        <ul class="mud-group" style="margin:12px 0">
                            @forelse ($ous as $ou)
                                <li>
                                    <a class="mud-row__main" href="{{ route('admin.directory.users.index', ['ou' => $ou->id]) }}"><strong>{{ $ou->path }}</strong></a>
                                    @if ($ou->source === 'local')
                                        <form method="POST" action="{{ route('admin.directory.ous.delete', $ou->id) }}" onsubmit="return confirm('Delete this unit?')">@csrf<button class="mud-btn mud-btn--sm mud-btn--danger">Delete</button></form>
                                    @else<small class="mud-hint">from directory server</small>@endif
                                </li>
                            @empty<li><span class="mud-hint">No units yet.</span></li>@endforelse
                        </ul>
                        <form method="POST" action="{{ route('admin.directory.ous.store') }}" class="mud-form">
                            @csrf
                            <label class="mud-field mud-wide">New unit name<input name="name" required maxlength="190" placeholder="New unit name" value="{{ old('name') }}"></label>
                            <label class="mud-field mud-wide">Parent<select name="parent_id"><option value="">(top level)</option>@foreach ($ous as $ou)<option value="{{ $ou->id }}" @selected((string) old('parent_id') === (string) $ou->id)>@if (app()->getLocale() === 'tr'){{ $ou->path }} içinde @else inside {{ $ou->path }}@endif</option>@endforeach</select></label>
                            <div class="mud-wide"><button type="submit" class="mud-btn"><x-icon name="plus" :size="16" /> <span>Create unit</span></button></div>
                        </form>
                    </div>
                </details>
            </aside>
        @endif
    </div>
</section>
<script>
    (function () {
        document.querySelectorAll('[data-mud-open]').forEach(function (a) {
            a.addEventListener('click', function (e) {
                var d = document.getElementById(a.getAttribute('data-mud-open'));
                if (!d) return;
                e.preventDefault(); d.open = true; d.scrollIntoView({ behavior: 'smooth', block: 'center' });
                var f = d.querySelector('input'); if (f) f.focus({ preventScroll: true });
            });
        });
    })();
</script>
<style>
    html[data-ui="modern"] .mud-search { display: flex; align-items: center; gap: 10px; padding: 8px 8px 8px 18px; border-radius: 999px; margin-bottom: 14px; }
    html[data-ui="modern"] .mud-search input[type="search"] { flex: 1 1 auto; min-width: 0; border: 0 !important; outline: 0; background: none !important; box-shadow: none !important; color: var(--lg-text) !important; font: 500 16px var(--lg-font); padding: 8px 4px; }
    html[data-ui="modern"] .mud-filters { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 8px; }
    html[data-ui="modern"] .mud-contacts__grid { display: grid; grid-template-columns: minmax(0, 1fr) 360px; gap: 18px; align-items: start; }
    html[data-ui="modern"] .mud-contacts__side { display: grid; gap: 12px; position: sticky; top: 12px; }
    html[data-ui="modern"] .mud-letter { margin: 18px 0 6px 10px; font-size: 13px; font-weight: 700; color: var(--lg-text-3); letter-spacing: .04em; }
    html[data-ui="modern"] .mud-group.mu-lg { padding: 0; }
    html[data-ui="modern"] .mud-group > li:has(> .mud-contact) { padding: 0; }
    html[data-ui="modern"] .mud-contact { display: flex; align-items: center; gap: 14px; width: 100%; padding: 10px 16px; transition: background-color .2s, transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mud-contact:hover { background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mud-contact:active { transform: scale(.985); }
    html[data-ui="modern"] .mud-contact__src { font-size: 12px; color: var(--lg-text-3); white-space: nowrap; }
    html[data-ui="modern"] .mud-contacts__side .mud-sheet__body { padding: 16px; border-radius: var(--lg-r-lg); }
    @media (max-width: 1100px) { html[data-ui="modern"] .mud-contacts__grid { grid-template-columns: minmax(0, 1fr); } html[data-ui="modern"] .mud-contacts__side { position: static; } }
    @media (max-width: 640px) { html[data-ui="modern"] .mud-contact__src { display: none; } html[data-ui="modern"] .mud-seg { max-width: 100%; } html[data-ui="modern"] .mud-contact { flex-wrap: wrap; } }
</style>
