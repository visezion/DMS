{{--
    Modern view, Directory > Person: the "contact card". A large avatar hero with the person's state, an actions dock for the state
    changes, the details as one inset-grouped form (label left, value right), the directory attributes of a read-only person, and the
    person's groups as chips. Reads the classic page's variables. Shown only in the modern view (.mu-only).
--}}
@php
    $muTone = ['active' => 'success', 'suspended' => 'warning', 'disabled' => 'neutral', 'deleted' => 'danger'][$person->state] ?? 'neutral';
    $muWords = preg_split('/[\s._@-]+/u', trim((string) ($person->display_name ?: $person->username)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $muIni = '';
    foreach (array_slice($muWords, 0, 2) as $w) { $muIni .= mb_strtoupper(mb_substr($w, 0, 1)); }
    $muDis = $readOnly || ! $canManage;
    $muAttrs = $person->custom_attributes ?? [];
    $muDms = collect($muAttrs)->filter(fn ($v, $k) => str_starts_with((string) $k, 'dms.'));
    $muDir = collect($muAttrs)->reject(fn ($v, $k) => str_starts_with((string) $k, 'dms.'));
    $muFields = [['username', 'User name'], ['display_name', 'Full name'], ['email', 'Email'], ['employee_id', 'Employee id'], ['department', 'Department'], ['title', 'Job title'], ['location', 'Location']];
@endphp
<section class="mu-only mud mud-card" data-mud="user" aria-label="Person">
    <a class="mud-back mud-rise" href="{{ route('admin.directory.users.index') }}"><x-icon name="arrow-left" :size="16" /> <span>People</span></a>

    <header class="mu-lg mud-glass mud-glass--xl mud-hero mud-rise" style="--i:1">
        <span class="mud-av mud-av--lg" translate="no">{{ $muIni ?: '?' }}</span>
        <div class="mud-hero__text">
            <h1 class="mud-title" translate="no">{{ $person->display_name ?: $person->username }}</h1>
            <div class="mud-hero__chips">
                <span class="mud-chip" translate="no">{{ $person->username }}</span>
                <span class="mud-chip" data-tone="{{ $muTone }}">{{ ucfirst($person->state) }}</span>
                <span class="mud-chip">{{ $readOnly ? $sourceLabel : 'DMS' }}</span>
                @if ($person->email)<span class="mud-chip" translate="no">{{ $person->email }}</span>@endif
            </div>
        </div>
        @if ($canManage && ! $readOnly)
            <div class="mud-dock" aria-label="Status">
                @foreach (['active' => 'Make active', 'suspended' => 'Suspend', 'disabled' => 'Disable', 'deleted' => 'Mark deleted'] as $state => $label)
                    @continue($person->state === $state)
                    <form method="POST" action="{{ route('admin.directory.users.state', $person->id) }}" @if ($state === 'deleted') onsubmit="return confirm('Mark this person as deleted?')" @endif>@csrf<input type="hidden" name="state" value="{{ $state }}"><button type="submit" class="mud-btn mud-btn--sm {{ $state === 'active' ? 'mud-btn--primary' : ($state === 'deleted' ? 'mud-btn--danger' : '') }}">{{ $label }}</button></form>
                @endforeach
            </div>
        @endif
    </header>
    @if ($canManage && ! $readOnly)<p class="mud-hint mud-dock-note">Suspended: temporarily blocked. Disabled: left or no longer allowed. Deleted: kept as a record, hidden from lists.</p>@endif

    @if ($readOnly)
        <div class="mu-lg mud-glass mud-note mud-rise" style="--i:2" role="note">
            <x-icon name="lock" :size="18" />
            <div>
                <p>This person comes from {{ $sourceLabel }} and is read-only here. Change it in the source directory; the next sync updates DMS.</p>
                @if ($person->last_synced_at)<p class="mud-hint">Last synchronized {{ $person->last_synced_at->diffForHumans() }}.</p>@endif
                @if ($person->missing_syncs > 0)<p class="mud-hint">Not found in the directory for {{ $person->missing_syncs }} sync(s) in a row.</p>@endif
            </div>
        </div>
        @if ($muDms->isNotEmpty() || $muDir->isNotEmpty())
            <p class="mud-group-label">From the directory</p>
            <div class="mu-lg mud-glass mud-rise" style="--i:3">
                <ul class="mud-attn">
                    @if (($muDms['dms.disabled_reason'] ?? null) === 'locked')<li data-tone="danger">Locked by an administrator in the directory, so DMS treats this person as disabled.</li>@endif
                    @if (($muDms['dms.disabled_reason'] ?? null) === 'expired')<li data-tone="danger">The account has expired in the directory, so DMS treats this person as disabled.</li>@endif
                    @if (($muDms['dms.lock'] ?? null) === 'lockout')<li data-tone="warning">Temporarily locked out after wrong passwords. This ends by itself; DMS does not disable the person for it.</li>@endif
                    @if (isset($muDms['dms.expires_at']))<li>Account expires: <span translate="no">{{ \Illuminate\Support\Carbon::parse($muDms['dms.expires_at'])->format('Y-m-d H:i') }}</span> UTC</li>@endif
                </ul>
                @if ($muDir->isNotEmpty())
                    <dl class="mud-attrs">@foreach ($muDir as $k => $v)<dt translate="no">{{ $k }}</dt><dd translate="no">{{ $v }}</dd>@endforeach</dl>
                    <p class="mud-hint">Use these in dynamic groups and role rules as attr.&lt;name&gt;.</p>
                @endif
            </div>
        @endif
    @endif

    <p class="mud-group-label">Details</p>
    <form method="POST" action="{{ route('admin.directory.users.update', $person->id) }}" class="mud-rise" style="--i:3">
        @csrf
        <div class="mud-group mu-lg">
            @foreach ($muFields as [$name, $label])
                <label class="mud-row mud-edit"><span class="mud-edit__label">{{ $label }}</span><input name="{{ $name }}" value="{{ old($name, $person->{$name}) }}" @disabled($muDis)></label>
            @endforeach
            <label class="mud-row mud-edit"><span class="mud-edit__label">Unit</span>
                @if ($readOnly)<input value="{{ $ouPath }}" disabled>
                @else<select name="ou_id" @disabled(! $canManage)><option value="">(none)</option>@foreach ($ous as $ou)<option value="{{ $ou->id }}" @selected(old('ou_id', $person->ou_id) === $ou->id)>{{ $ou->path }}</option>@endforeach</select>@endif</label>
            @unless ($readOnly)
                <label class="mud-row mud-edit mud-edit--area"><span class="mud-edit__label">More details (one "name = value" per line, for example cost-center = 4711)</span>
                    <textarea name="custom_attributes" rows="3" @disabled(! $canManage)>{{ old('custom_attributes', collect($person->custom_attributes ?? [])->map(fn ($v, $k) => $k.' = '.$v)->implode("\n")) }}</textarea></label>
            @endunless
            <label class="mud-row mud-edit"><span class="mud-edit__label">Linked console administrator account (optional)</span>
                <select name="console_user_id" @disabled(! $canManage)><option value="">(not an administrator)</option>
                    @foreach ($consoleUsers as $cu)<option value="{{ $cu->id }}" @selected((int) old('console_user_id', $person->console_user_id) === $cu->id)>{{ $cu->name }} - {{ $cu->email }}</option>@endforeach</select></label>
        </div>
        @foreach (['username', 'display_name', 'email', 'employee_id', 'department', 'title', 'location', 'ou_id', 'console_user_id'] as $f)@error($f)<p class="mud-err" role="alert">{{ $message }}</p>@enderror @endforeach
        @error('custom_attributes')<p class="mud-err" role="alert">{{ $message }} <span translate="no">{{ session('custom_attribute_lines') }}</span></p>@enderror
        @if ($canManage)<div class="mud-actions" style="margin-top:14px"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="check" :size="16" /> <span>Save</span></button></div>@endif
    </form>

    <p class="mud-group-label">Groups</p>
    <div class="mu-lg mud-glass mud-rise" style="--i:4">
        <p class="mud-hint" style="margin-bottom:10px">Including groups this person is in because a group they belong to sits inside another group.</p>
        <div class="mud-chips">
            @forelse ($groups as $g)<a class="mud-chip mud-chip--link" href="{{ route('admin.directory.groups.show', $g->id) }}">{{ $g->name }}</a>@empty<span class="mud-hint">Not in any group.</span>@endforelse
        </div>
    </div>
</section>
<style>
    html[data-ui="modern"] .mud-card { max-width: 860px; }
    html[data-ui="modern"] .mud-back { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 12px; font-size: 14px; font-weight: 600; color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .mud-back:hover { color: var(--lg-text) !important; }
    html[data-ui="modern"] .mud-hero { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 22px; align-items: center; }
    html[data-ui="modern"] .mud-hero .mud-title { font-size: clamp(26px, 3.4vw, 38px); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-hero__chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
    html[data-ui="modern"] .mud-dock { grid-column: 1 / -1; display: flex; flex-wrap: wrap; gap: 8px; padding-top: 16px; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mud-dock form { margin: 0; }
    html[data-ui="modern"] .mud-dock-note { margin: 8px 0 14px 8px; }
    html[data-ui="modern"] .mud-note { display: flex; gap: 12px; margin-top: 14px; font-size: 14px; line-height: 1.45; }
    html[data-ui="modern"] .mud-attn { margin: 0 0 8px; padding: 0; list-style: none; display: grid; gap: 6px; font-size: 14px; }
    html[data-ui="modern"] .mud-attn li[data-tone]::before { content: ""; display: inline-block; width: 8px; height: 8px; margin-right: 8px; border-radius: 50%; background: var(--lg-warn); }
    html[data-ui="modern"] .mud-attn li[data-tone="danger"]::before { background: var(--lg-bad); }
    html[data-ui="modern"] .mud-attrs { margin: 0 0 8px; display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 4px 18px; font-size: 13px; }
    html[data-ui="modern"] .mud-attrs dt { color: var(--lg-text-3); } html[data-ui="modern"] .mud-attrs dd { margin: 0; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-edit { cursor: text; }
    html[data-ui="modern"] .mud-edit__label { flex: 0 0 38%; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-edit :is(input, select, textarea) { flex: 1 1 auto; min-width: 0; border: 0 !important; background: none !important; box-shadow: none !important; outline: 0; color: var(--lg-text) !important; font: 500 15px var(--lg-font); text-align: right; padding: 6px 0; }
    html[data-ui="modern"] .mud-edit :is(input, select, textarea):focus { background: rgba(255, 255, 255, .08) !important; border-radius: 10px; padding: 6px 10px; }
    html[data-ui="modern"] .mud-edit :is(input, select, textarea):disabled { opacity: .7; }
    html[data-ui="modern"] .mud-edit--area { flex-wrap: wrap; } html[data-ui="modern"] .mud-edit--area .mud-edit__label { flex-basis: 100%; }
    html[data-ui="modern"] .mud-edit--area textarea { text-align: left; flex-basis: 100%; }
    html[data-ui="modern"] .mud-chips { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mud-chip--link:hover { background: var(--lg-control-on); color: var(--lg-on-light) !important; }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mud-hero { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mud-edit { flex-wrap: wrap; } html[data-ui="modern"] .mud-edit__label { flex-basis: 100%; }
        html[data-ui="modern"] .mud-edit :is(input, select, textarea) { text-align: left; width: 100%; }
    }
</style>
