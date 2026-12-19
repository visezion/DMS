{{--
    Modern view, Directory > Computers: "Machine shelf". Each computer object is a small glass machine card with its state lamp, unit and
    OS, and the linked-device picker on its face. Search and "Link by host name" sit in a toolbar; "Add a computer" is a sheet.
    Reads the view's $computers, $devices, $allDevices, $ous, $ouPaths, $q, $canManage. Real data only. Shown only in the modern view.
--}}
@php
    $muLinked = $computers->getCollection()->filter(fn ($c) => $c->device_id)->count();
    $muStateTone = fn ($s) => match ($s) { 'active' => 'success', 'disabled', 'suspended' => 'warning', default => null };
@endphp
<section class="mu-only mud mud-dc" data-mu-desk="directory-computers" aria-label="Computers">
    <header class="mud-head">
        <div>
            <p class="mud-eyebrow">Directory</p>
            <h1 class="mud-title">Computers</h1>
            <p class="mud-sub">Computer objects of your organization. Linking one to an enrolled device ties the directory entry to the managed machine.</p>
        </div>
        <div class="mud-actions">
            <form method="GET" class="mud-dc-search mu-lg" role="search">
                <x-icon name="search" :size="16" />
                <input type="search" name="q" value="{{ $q }}" placeholder="Search computers" aria-label="Search computers" maxlength="100">
                <button type="submit" class="mud-btn mud-btn--primary mud-btn--sm">Search</button>
            </form>
            @if($canManage)<form method="POST" action="{{ route('admin.directory.computers.auto-link') }}">@csrf<button type="submit" class="mud-btn"><x-icon name="link" :size="16" /> Link by host name</button></form>@endif
        </div>
    </header>

    @if($computers->count() === 0)
        <div class="mu-lg mud-glass mud-glass--xl mud-empty">
            <x-icon name="monitor" :size="34" />
            @if(trim((string) $q) !== '')
                <h3>Nothing matches your search.</h3>
                <p><a href="{{ url()->current() }}">Clear the search</a></p>
            @else
                <h3>No computers yet.</h3>
                <p>Add a computer below, or link them by host name once devices are enrolled.</p>
            @endif
        </div>
    @else
        <ul class="mud-dc-shelf">
            @foreach($computers as $i => $c)
                @php $tone = $muStateTone($c->state); @endphp
                <li class="mud-dc-unit mu-lg mud-rise" style="--i: {{ min($i, 14) }}" data-linked="{{ $c->device_id ? '1' : '0' }}">
                    <div class="mud-dc-screen" aria-hidden="true"><x-icon name="monitor" :size="30" /><i class="mud-dc-led" @if($tone) data-tone="{{ $tone }}" @endif></i></div>
                    <div class="mud-dc-id">
                        <strong translate="no">{{ $c->name }}</strong>
                        @if($c->os)<small translate="no">{{ $c->os }}</small>@endif
                        <span class="mud-dc-tags">
                            @if($c->state)<span class="mud-chip" @if($tone) data-tone="{{ $tone }}" @endif>{{ $c->state }}</span>@endif
                            <span class="mud-chip">{{ $c->source === 'local' ? 'DMS' : 'Directory server' }}</span>
                            @if(($ouPaths[$c->ou_id] ?? '') !== '')<span class="mud-chip" translate="no">{{ $ouPaths[$c->ou_id] }}</span>@endif
                        </span>
                    </div>
                    <div class="mud-dc-link">
                        @if($canManage)
                            <form method="POST" action="{{ route('admin.directory.computers.link', $c->id) }}">@csrf
                                <label class="mud-field"><span>Linked device</span>
                                    <select name="device_id" aria-label="Linked device"><option value="">(none)</option>@foreach($allDevices as $d)<option value="{{ $d->id }}" @selected($c->device_id === $d->id)>{{ $d->hostname }}</option>@endforeach</select></label>
                                <button type="submit" class="mud-btn mud-btn--sm">Save</button></form>
                        @else
                            <span class="mud-eyebrow">Linked device</span>
                            <strong translate="no">{{ $devices[$c->device_id]->hostname ?? '-' }}</strong>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
        <div class="mud-pager">{{ $computers->links() }}</div>
    @endif

    @if($canManage)
        <details class="mud-sheet mud-dc-new" @if($errors->any()) open @endif>
            <summary class="mud-btn mud-btn--primary"><x-icon name="plus" :size="16" /> Add a computer</summary>
            <div class="mud-sheet__body mu-lg mud-glass mud-glass--xl">
                <form method="POST" action="{{ route('admin.directory.computers.store') }}" class="mud-form">
                    @csrf
                    <label class="mud-field">Name *<input name="name" required maxlength="190"></label>
                    <label class="mud-field">Linked device<select name="device_id"><option value="">(none)</option>@foreach($allDevices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select></label>
                    <label class="mud-field">Unit<select name="ou_id"><option value="">(none)</option>@foreach($ous as $ou)<option value="{{ $ou->id }}">{{ $ou->path }}</option>@endforeach</select></label>
                    <div class="mud-wide mud-actions"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="plus" :size="16" /> Add computer</button></div>
                </form>
            </div>
        </details>
    @endif
</section>

<style>
    html[data-ui="modern"] .mud-dc-search { display: flex; align-items: center; gap: 8px; padding: 6px 6px 6px 16px; border-radius: 999px; }
    html[data-ui="modern"] .mud-dc-search input { flex: 1 1 auto; min-width: 0; width: 200px; background: none !important; border: 0 !important; box-shadow: none !important; color: var(--lg-text) !important; font: 500 15px var(--lg-font); outline: 0; }
    html[data-ui="modern"] .mud-dc-shelf { list-style: none; margin: 0; padding: 0; display: grid; gap: 14px; grid-template-columns: repeat(auto-fill, minmax(330px, 1fr)); }
    html[data-ui="modern"] .mud-dc-unit { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 14px 16px; padding: 18px; border-radius: var(--lg-r-lg); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mud-dc-unit:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .mud-dc-screen { position: relative; display: grid; place-items: center; width: 76px; height: 58px; border-radius: 12px; background: rgba(0, 0, 0, .35); border: 1px solid var(--lg-border); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mud-dc-unit[data-linked="0"] .mud-dc-screen svg { opacity: .45; }
    html[data-ui="modern"] .mud-dc-led { position: absolute; right: 6px; bottom: 6px; width: 7px; height: 7px; border-radius: 50%; background: #71717a; }
    html[data-ui="modern"] .mud-dc-led[data-tone="success"] { background: var(--lg-ok); animation: mud-pulse 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mud-dc-led[data-tone="warning"] { background: var(--lg-warn); }
    html[data-ui="modern"] .mud-dc-id { display: grid; gap: 4px; min-width: 0; align-content: start; }
    html[data-ui="modern"] .mud-dc-id strong { font-size: 17px; font-weight: 650; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-dc-id small { font-size: 13px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-dc-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px; }
    html[data-ui="modern"] .mud-dc-tags .mud-chip { font-size: 11.5px; padding: 3px 9px; }
    html[data-ui="modern"] .mud-dc-link { grid-column: 1 / -1; padding-top: 12px; border-top: 1px solid var(--lg-sep); display: grid; gap: 4px; }
    html[data-ui="modern"] .mud-dc-link form { display: flex; align-items: flex-end; gap: 8px; }
    html[data-ui="modern"] .mud-dc-link .mud-field { flex: 1 1 auto; min-width: 0; }
    html[data-ui="modern"] .mud-dc-new { margin-top: 22px; }
    html[data-ui="modern"] .mud-dc-new > summary { display: inline-flex; }
    @media (max-width: 760px) { html[data-ui="modern"] .mud-dc-shelf { grid-template-columns: minmax(0, 1fr); } html[data-ui="modern"] .mud-dc-search input { width: 120px; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mud-dc-unit { transition: none; } html[data-ui="modern"] .mud-dc-led { animation: none !important; } }
</style>
