{{--
    Modern view, Printing > Shared printers of a print server: "The share picker". The server is a header lens (name and address); every shared printer is a tappable
    row with a round tick (like picking photos): ticking fills the circle, a floating capsule counts the chosen shares and adds them. A select-all row on top.
    Same form, route, field name (shares[]) and notes as the classic table, which stays underneath (data-pk-classic). Reads $server, $shares, $have, $unusable and $dropped.
--}}
@include('partials.modern-desk.printing-kit')
@php
    $pkHost = trim((string) data_get($server->config, 'host'));
    $pkPickable = collect($shares)->filter(fn ($s) => ! in_array(strtolower($s['name']), $have, true))->count();
@endphp
<div class="mu-only pk" data-pk-shares>
    <header class="pk-srvhead mu-lg" style="--i: 0">
        <span class="pk-led pk-led--ok" aria-hidden="true"></span>
        <div>
            <p class="pk-srvhead__name" translate="no">{{ \App\Services\Printing\PrintStatusText::serverName($server->name) }}</p>
            @if ($pkHost !== '')<p class="pk-srvhead__host" translate="no">{{ $pkHost }}</p>@endif
        </div>
        <a class="pk-btn pk-btn--sm" href="{{ route('admin.printing.servers') }}">Back to the print servers</a>
    </header>
    <p class="pk-note" style="--i: 1">DMS read this list from the print server. Nothing was changed on the server. Tick the shared printers to add as printers in DMS.</p>

    @if ($shares === [] && ($unusable ?? []) !== [])
        <div class="pk-warn mu-lg" data-pk-unusable>
            <p>These printer shares cannot be added yet, because a printer share name in DMS may only use letters, digits, single spaces, dot, dash and underscore:</p>
            <ul>@foreach ($unusable as $u)<li translate="no">{{ $u }}</li>@endforeach</ul>
            <p>Give the share a simpler name on the print server (for example Lab-Printer-1), or add the printer by its own network address on the Printers page.</p>
        </div>
    @elseif ($shares === [])
        <div class="pk-empty mu-lg" style="--i: 2" data-pk-shares-empty><h3>The print server has no shared printers.</h3></div>
    @else
        <form method="post" action="{{ route('admin.printing.windows-shares.add', ['serverId' => $server->id]) }}" class="pk" data-pk-shares-form>@csrf
            <ul class="pk-group mu-lg" style="--i: 2">
                <li class="pk-row">
                    <input type="checkbox" class="pk-tick mu-switch" data-pk-all aria-label="Select all" @disabled($pkPickable === 0)>
                    <span class="pk-row__text"><span class="pk-row__title">Select all</span></span>
                </li>
                @foreach ($shares as $share)
                    @php $isPrinter = in_array(strtolower($share['name']), $have, true); @endphp
                    <li class="pk-row pk-share" data-pk-share="{{ $share['name'] }}">
                        @if (! $isPrinter)<input type="checkbox" class="pk-tick mu-switch" name="shares[]" value="{{ $share['name'] }}" aria-label="{{ $share['name'] }}" id="pk-share-{{ $loop->index }}" data-pk-pick>@else<span class="pk-tick pk-tick--done" aria-hidden="true">✓</span>@endif
                        <label class="pk-row__text" @if (! $isPrinter) for="pk-share-{{ $loop->index }}" @endif>
                            <span class="pk-row__title" translate="no">{{ $share['name'] }}</span>
                            @if ($share['comment'] !== '')<span class="pk-row__sub" translate="no">{{ $share['comment'] }}</span>@endif
                        </label>
                        @if ($isPrinter)<span class="pk-chip"><span class="pk-led pk-led--ok" aria-hidden="true"></span>Is a printer</span>@endif
                    </li>
                @endforeach
            </ul>
            @if (collect($shares)->contains(fn ($s) => str_contains($s['name'], ' ')))
                <p class="pk-note" data-pk-space-note>Shared printers with a space in the name need DMS agent 1.13.1 or newer on the PC. A PC with an older agent does not get that printer yet and says so on its page; its other printers are not affected.</p>
            @endif
            @if (($unusable ?? []) !== [])
                <div class="pk-warn mu-lg" data-pk-unusable>
                    <p>These printer shares cannot be added yet, because a printer share name in DMS may only use letters, digits, single spaces, dot, dash and underscore:</p>
                    <ul>@foreach ($unusable as $u)<li translate="no">{{ $u }}</li>@endforeach</ul>
                    <p>Give the share a simpler name on the print server (for example Lab-Printer-1), or add the printer by its own network address on the Printers page.</p>
                </div>
            @elseif ($dropped > 0)
                <p class="pk-note">Some shares were left out because DMS cannot use their names (hidden shares, or names with unusual characters).</p>
            @endif
            <div class="pk-dock mu-lg"><button type="submit" class="pk-btn pk-btn--primary" data-pk-submit>Add the chosen shares as printers</button><span class="pk-sub">Chosen: <b data-pk-count>0</b></span></div>
        </form>
        <script>
            (function () {
                var form = document.querySelector('[data-pk-shares-form]');
                if (!form) { return; }
                var all = form.querySelector('[data-pk-all]');
                var picks = form.querySelectorAll('[data-pk-pick]');
                var count = form.querySelector('[data-pk-count]');
                var submit = form.querySelector('[data-pk-submit]');
                function update() {
                    var n = form.querySelectorAll('[data-pk-pick]:checked').length;
                    if (count) { count.textContent = String(n); }
                    if (submit) { submit.disabled = n === 0; }
                    if (all) { all.checked = n > 0 && n === picks.length; }
                    picks.forEach(function (c) { var li = c.closest('.pk-share'); if (li) { li.classList.toggle('is-on', c.checked); } });
                }
                if (all) { all.addEventListener('change', function () { picks.forEach(function (c) { c.checked = all.checked; }); update(); }); }
                picks.forEach(function (c) { c.addEventListener('change', update); });
                update();
            })();
        </script>
    @endif
</div>
<style>
html[data-ui="modern"] .pk-srvhead { display: flex; align-items: center; gap: 14px; padding: 16px 20px; border-radius: var(--lg-r-xl); flex-wrap: wrap; }
html[data-ui="modern"] .pk-srvhead > div { flex: 1; min-width: 0; }
html[data-ui="modern"] .pk-srvhead__name { margin: 0; font: 700 20px/1.2 var(--lg-font); letter-spacing: -.02em; overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-srvhead__host { margin: 2px 0 0; font: 400 13px/1.3 var(--lg-font); color: var(--lg-text-2); overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-tick { appearance: none; -webkit-appearance: none; flex: none; width: 26px; height: 26px; margin: 0; border-radius: 50%; border: 2px solid rgba(255, 255, 255, .4); background: transparent; cursor: pointer; display: grid; place-items: center; transition: background .25s var(--lg-spring), transform .25s var(--lg-spring); }
html[data-ui="modern"] .pk-tick:checked { background: #f5f5f7; border-color: #f5f5f7; }
html[data-ui="modern"] .pk-tick:checked::after { content: "✓"; color: #0b0b0f; font: 800 14px/1 var(--lg-font); }
html[data-ui="modern"] .pk-tick:active { transform: scale(.88); }
html[data-ui="modern"] .pk-tick:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 2px; }
html[data-ui="modern"] .pk-tick:disabled { opacity: .4; cursor: default; }
html[data-ui="modern"] .pk-tick--done { border-color: var(--lg-ok); color: var(--lg-ok); font: 800 13px/1 var(--lg-font); cursor: default; }
html[data-ui="modern"] .pk-share { transition: background .2s; }
html[data-ui="modern"] .pk-share.is-on { background: rgba(255, 255, 255, .08); }
html[data-ui="modern"] .pk-share .pk-row__text { cursor: pointer; }
html[data-ui="modern"] .pk-sub { font: 500 13px/1 var(--lg-font); color: var(--lg-text-2); padding: 0 6px; }
html[data-ui="modern"] .pk-sub b { color: var(--lg-text); font-variant-numeric: tabular-nums; }
html[data-ui="modern"] .pk-warn { padding: 16px 20px; border-radius: var(--lg-r-lg); border-left: 3px solid var(--lg-warn); font: 400 13px/1.5 var(--lg-font); color: var(--lg-text); }
html[data-ui="modern"] .pk-warn p { margin: 0 0 6px; }
html[data-ui="modern"] .pk-warn ul { margin: 0 0 6px; padding-left: 20px; }
</style>
