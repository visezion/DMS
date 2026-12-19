{{--
    Modern view, Printing > PaperCut client: "The install line". Three stages on one vertical line, like the steps of a phone setup: a numbered node lights up when the
    stage is done (client uploaded, server set, groups installing); each stage is a glass sheet with its own form (same routes, field names client_zip, server_name,
    server_ip, server_port, group_ids[], permissions and validation messages as the classic page, which stays underneath inside data-pk-classic). Groups are
    tappable chips, the install status of each group is a row with three counters. Reads $version, $package, $madeHere, $server, $serverFromConnector, $printingOn,
    $groups, $status and $can.
--}}
@include('partials.modern-desk.printing-kit')
@php
    $pcUp = $version !== null && $package !== null;
    $pcReady = $pcUp && $madeHere;
    $pcServerSet = is_array($server) && trim((string) ($server['server-name'] ?? '').(string) ($server['server-ip'] ?? '')) !== '';
    $pcAssigned = collect($groups)->contains(fn ($g) => $g['assigned']);
@endphp
<div class="mu-only pk" data-pk-papercut>
    <ol class="pk-line">
        {{-- Stage 1 --}}
        <li class="pk-stage" style="--k: 0" data-done="{{ $pcReady ? '1' : '0' }}" data-pk-stage="upload">
            <span class="pk-stage__node" aria-hidden="true">{{ $pcReady ? '✓' : '1' }}</span>
            <section class="pk-sheet mu-lg" data-papercut-client-upload-modern>
                <h3 class="pk-sheet__title">1. Upload the PaperCut client</h3>
                <p class="pk-sheet__lead">DMS uses the client files of your own PaperCut server and ships nothing of PaperCut.</p>
                <ol class="pk-steps">
                    <li><span>Open the client folder of your PaperCut server. Your PaperCut server shares it on the network as:</span> <code translate="no">\\papercut-server\PCClient\win</code><br><span>A PC where PaperCut's own installer put the client has the same files in its client folder, for example:</span> <code translate="no">C:\Program Files (x86)\PaperCut MF Client</code></li>
                    <li>Zip the whole folder: right-click it, Send to, Compressed (zipped) folder.</li>
                    <li>Upload the ZIP here. DMS checks that the MSI and all the files it needs are in it, reads the version and the server address, and makes the software package.</li>
                </ol>
                @if ($pcUp)
                    <p class="pk-state"><span class="pk-led pk-led--ok" aria-hidden="true"></span><span><span>Ready:</span> <strong translate="no">{{ $package->name }} {{ $version->version }}</strong>. <a href="{{ route('admin.packages.show', ['packageId' => $package->id]) }}">Open the package</a></span></p>
                    @unless ($madeHere)
                        <p class="pk-state"><span class="pk-led pk-led--warn" aria-hidden="true"></span><span>This package was not made on this page. Upload the client folder here so that DMS can install it.</span></p>
                    @endunless
                @else
                    <p class="pk-state"><span class="pk-led" aria-hidden="true"></span><span>No PaperCut client is uploaded yet.</span></p>
                @endif
                @if ($can['upload'])
                    <form method="post" action="{{ route('admin.printing.papercut-client.upload') }}" enctype="multipart/form-data" class="pk-drop">@csrf
                        <label class="pk-drop__zone">
                            <span class="pk-lbl">ZIP of the client folder</span>
                            <input type="file" name="client_zip" accept=".zip" required class="pk-field pk-file {{ $errors->has('client_zip') ? 'is-bad' : '' }}">
                            @error('client_zip')<span class="pk-err" role="alert">{{ $message }}</span>@enderror
                        </label>
                        <button type="submit" class="pk-btn pk-btn--primary">Upload and check</button>
                    </form>
                @endif
            </section>
        </li>

        {{-- Stage 2 --}}
        <li class="pk-stage" style="--k: 1" data-done="{{ $pcServerSet ? '1' : '0' }}" data-pk-stage="server">
            <span class="pk-stage__node" aria-hidden="true">{{ $pcServerSet ? '✓' : '2' }}</span>
            <section class="pk-sheet mu-lg" data-papercut-client-server-modern>
                <h3 class="pk-sheet__title">2. The PaperCut server the client connects to</h3>
                <p class="pk-sheet__lead">Read from the ZIP. Change it only if the PCs must reach PaperCut at another address.</p>
                @if ($server === null && $serverFromConnector !== '')
                    <p class="pk-state"><span class="pk-led" aria-hidden="true"></span><span><span>Not set here: the address of the PaperCut connection is used:</span> <strong translate="no">{{ $serverFromConnector }}</strong></span></p>
                @endif
                <form method="post" action="{{ route('admin.printing.papercut-client.server') }}" class="pk-srv">@csrf
                    <label><span class="pk-lbl">Server name</span><input name="server_name" value="{{ old('server_name', $server['server-name'] ?? '') }}" maxlength="253" class="pk-field {{ $errors->has('server_name') ? 'is-bad' : '' }}" placeholder="papercut.example.org" @disabled(! $can['manage'])>@error('server_name')<span class="pk-err" role="alert">{{ $message }}</span>@enderror</label>
                    <label><span class="pk-lbl">IP address</span><input name="server_ip" value="{{ old('server_ip', $server['server-ip'] ?? '') }}" maxlength="253" class="pk-field {{ $errors->has('server_ip') ? 'is-bad' : '' }}" placeholder="10.0.0.10" @disabled(! $can['manage'])>@error('server_ip')<span class="pk-err" role="alert">{{ $message }}</span>@enderror</label>
                    <label><span class="pk-lbl">Port</span><input name="server_port" type="number" min="1" max="65535" value="{{ old('server_port', $server['server-port'] ?? '9191') }}" class="pk-field {{ $errors->has('server_port') ? 'is-bad' : '' }}" @disabled(! $can['manage'])>@error('server_port')<span class="pk-err" role="alert">{{ $message }}</span>@enderror</label>
                    @if ($can['manage'])<button type="submit" class="pk-btn pk-btn--primary">Save</button>@endif
                </form>
                <p class="pk-note"><span>The ZIP already contains these values, so a fresh install uses them. When printing is turned on, DMS also keeps them in the client's config.properties on each PC (agent 1.10.0 or newer).</span>@unless ($printingOn) <span>Printing is turned off now.</span>@endunless</p>
            </section>
        </li>

        {{-- Stage 3 --}}
        <li class="pk-stage" style="--k: 2" data-done="{{ $pcAssigned ? '1' : '0' }}" data-pk-stage="deploy">
            <span class="pk-stage__node" aria-hidden="true">{{ $pcAssigned ? '✓' : '3' }}</span>
            <section class="pk-sheet mu-lg" data-papercut-client-deploy-modern>
                <h3 class="pk-sheet__title">3. Install on PCs</h3>
                <p class="pk-sheet__lead">Tick the groups. Every PC in them gets the client, and PCs that join these groups later get it too. The client then starts for every user who signs in.</p>
                @if (! $pcReady)
                    <p class="pk-state"><span class="pk-led" aria-hidden="true"></span><span>Upload the client first (step 1).</span></p>
                @elseif (count($groups) === 0)
                    <p class="pk-state"><span class="pk-led" aria-hidden="true"></span><span>There are no groups yet. <a href="{{ route('admin.groups.create-page') }}">Create a group</a></span></p>
                @else
                    <form method="post" action="{{ route('admin.printing.papercut-client.deploy') }}" class="pk-deploy">@csrf
                        <div class="pk-chips">
                            @foreach ($groups as $g)
                                <label class="pk-gchip" data-papercut-client-group-modern="{{ $g['id'] }}">
                                    <input class="mu-switch peer" type="checkbox" name="group_ids[]" value="{{ $g['id'] }}" @disabled($g['assigned'] || ! $can['install'])>
                                    <span><b translate="no">{{ $g['name'] }}</b><em>{{ $g['members'] }} PC(s)</em>@if ($g['assigned'])<i>Has it</i>@endif</span>
                                </label>
                            @endforeach
                        </div>
                        @error('group_ids')<span class="pk-err" role="alert">{{ $message }}</span>@enderror
                        @if ($can['install'])<button type="submit" class="pk-btn pk-btn--primary">Install on the ticked groups</button>@endif
                    </form>
                @endif

                @if (count($status) > 0)
                    <ul class="pk-stat" data-papercut-client-status-modern>
                        @foreach ($status as $row)
                            <li>
                                <a class="pk-stat__g" translate="no" href="{{ route('admin.groups.show', ['groupId' => $row['group']->id]) }}">{{ $row['group']->name }}</a>
                                <span class="pk-stat__n"><b>{{ $row['installed'] }}</b>Installed</span>
                                <span class="pk-stat__n {{ $row['failed'] > 0 ? 'is-bad' : '' }}"><b>{{ $row['failed'] }}</b>Failed</span>
                                <span class="pk-stat__n"><b>{{ $row['waiting'] }}</b>Waiting</span>
                                @if (count($row['failures']) > 0)<span class="pk-stat__why"><span class="pk-k">Why it failed</span>@foreach ($row['failures'] as $f)<span translate="no">{{ $f }}</span>@endforeach</span>@endif
                            </li>
                        @endforeach
                    </ul>
                    <p class="pk-note">To take the client off the PCs of a group, open the group and remove the package there: DMS then uninstalls it.</p>
                @endif
            </section>
        </li>
    </ol>
</div>
<style>
html[data-ui="modern"] [data-printing-page] [data-papercut-health] { border-radius: var(--lg-r-lg); background: var(--lg-fill), var(--lg-tint) !important; border-color: var(--lg-border) !important; color: var(--lg-text); }
html[data-ui="modern"] [data-printing-page] [data-papercut-health] :is(.text-emerald-900, .text-amber-900, .text-slate-700, .text-slate-600) { color: var(--lg-text) !important; }
html[data-ui="modern"] [data-printing-page] [data-papercut-health] .text-emerald-700 { color: var(--lg-ok) !important; }
html[data-ui="modern"] [data-printing-page] [data-papercut-health] .text-rose-700 { color: var(--lg-bad) !important; }
html[data-ui="modern"] [data-printing-page] [data-papercut-health] a { color: var(--lg-text); }
html[data-ui="modern"] [data-printing-page] [data-papercut-health][data-papercut-health-ok="0"] > p:first-child::before { content: ""; display: inline-block; width: 9px; height: 9px; margin-right: 8px; border-radius: 50%; background: var(--lg-warn); }
html[data-ui="modern"] [data-printing-page] [data-papercut-health][data-papercut-health-ok="1"] > p:first-child::before { content: ""; display: inline-block; width: 9px; height: 9px; margin-right: 8px; border-radius: 50%; background: var(--lg-ok); }

html[data-ui="modern"] .pk-line { list-style: none; margin: 0; padding: 0; display: grid; gap: 14px; position: relative; }
html[data-ui="modern"] .pk-stage { position: relative; display: grid; grid-template-columns: 44px minmax(0, 1fr); gap: 14px; animation: pk-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--k, 0) * 90ms + .1s); }
html[data-ui="modern"] .pk-stage::before { content: ""; position: absolute; left: 21px; top: 44px; bottom: -14px; width: 2px; background: var(--lg-sep); transform-origin: top; animation: pk-draw .7s calc(var(--k, 0) * .15s + .4s) var(--lg-spring) backwards; }
html[data-ui="modern"] .pk-stage:last-child::before { display: none; }
html[data-ui="modern"] .pk-stage__node { display: grid; place-items: center; width: 44px; height: 44px; border-radius: 50%; font: 700 16px/1 var(--lg-font); color: var(--lg-text); background: rgba(255, 255, 255, .12); border: 1px solid var(--lg-border); }
html[data-ui="modern"] .pk-stage[data-done="1"] .pk-stage__node { background: #f5f5f7; color: #0b0b0f; border-color: transparent; }
html[data-ui="modern"] .pk-sheet { padding: 20px 22px; border-radius: var(--lg-r-xl); min-width: 0; }
html[data-ui="modern"] .pk-sheet__title { margin: 0; font: 700 19px/1.25 var(--lg-font); letter-spacing: -.02em; }
html[data-ui="modern"] .pk-sheet__lead { margin: 4px 0 0; font: 400 13.5px/1.45 var(--lg-font); color: var(--lg-text-2); }
html[data-ui="modern"] .pk-steps { margin: 12px 0 0; padding: 0; list-style: none; counter-reset: pks; display: grid; gap: 8px; }
html[data-ui="modern"] .pk-steps li { counter-increment: pks; position: relative; padding: 10px 14px 10px 44px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .05); font: 400 13px/1.5 var(--lg-font); color: var(--lg-text-2); overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-steps li::before { content: counter(pks); position: absolute; left: 12px; top: 10px; width: 22px; height: 22px; border-radius: 50%; display: grid; place-items: center; background: rgba(255, 255, 255, .14); color: var(--lg-text); font: 700 12px/1 var(--lg-font); }
html[data-ui="modern"] .pk-steps code, html[data-ui="modern"] .pk-sheet code { font-size: 12px; padding: 2px 7px; border-radius: 8px; background: rgba(0, 0, 0, .3); color: var(--lg-text); word-break: break-all; }
html[data-ui="modern"] .pk-state { display: flex; gap: 10px; align-items: flex-start; margin: 14px 0 0; font: 500 13.5px/1.45 var(--lg-font); color: var(--lg-text); }
html[data-ui="modern"] .pk-state .pk-led { margin-top: 5px; }
html[data-ui="modern"] .pk-state a, html[data-ui="modern"] .pk-sheet a { color: var(--lg-text); }
html[data-ui="modern"] .pk-drop { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-top: 14px; }
html[data-ui="modern"] .pk-drop__zone { flex: 1 1 280px; min-width: 0; display: block; }
html[data-ui="modern"] .pk-file { padding: 7px 10px; border-style: dashed; }
html[data-ui="modern"] .pk-file::file-selector-button { margin-right: 12px; padding: 6px 14px; border: 0; border-radius: 999px; background: var(--lg-control-on, #f5f5f7); color: var(--lg-on-light, #0b0b0f); font: 600 12.5px var(--lg-font); cursor: pointer; }
html[data-ui="modern"] .pk-srv { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; align-items: end; margin-top: 14px; }
html[data-ui="modern"] .pk-srv label { display: block; min-width: 0; }
html[data-ui="modern"] .pk-deploy { display: grid; gap: 14px; margin-top: 14px; justify-items: start; }
html[data-ui="modern"] .pk-chips { display: flex; flex-wrap: wrap; gap: 8px; }
html[data-ui="modern"] .pk-gchip { position: relative; cursor: pointer; }
html[data-ui="modern"] .pk-gchip input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; }
html[data-ui="modern"] .pk-gchip > span { display: flex; align-items: baseline; gap: 8px; padding: 9px 16px; border-radius: 999px; background: rgba(255, 255, 255, .08); border: 1px solid var(--lg-border); transition: background .3s var(--lg-spring), transform .25s var(--lg-spring); }
html[data-ui="modern"] .pk-gchip b { font: 650 14px/1.2 var(--lg-font); }
html[data-ui="modern"] .pk-gchip em { font: 400 12px/1.2 var(--lg-font); font-style: normal; color: var(--lg-text-2); }
html[data-ui="modern"] .pk-gchip i { font: 700 11px/1 var(--lg-font); font-style: normal; padding: 3px 8px; border-radius: 999px; background: var(--lg-ok); color: #052e1f; }
html[data-ui="modern"] .pk-gchip input:checked + span { background: #f5f5f7; color: #0b0b0f; }
html[data-ui="modern"] .pk-gchip input:checked + span em { color: #3f3f46; }
html[data-ui="modern"] .pk-gchip input:disabled + span { opacity: .6; cursor: default; }
html[data-ui="modern"] .pk-gchip input:focus-visible + span { outline: 2px solid #f4f4f5; outline-offset: 2px; }
html[data-ui="modern"] .pk-gchip:active > span { transform: scale(.97); }
html[data-ui="modern"] .pk-stat { list-style: none; margin: 18px 0 0; padding: 4px 0; border-radius: var(--lg-r-lg); background: rgba(255, 255, 255, .05); }
html[data-ui="modern"] .pk-stat li { display: grid; grid-template-columns: minmax(120px, 1.4fr) repeat(3, minmax(64px, .5fr)); gap: 6px 14px; align-items: center; padding: 12px 16px; position: relative; }
html[data-ui="modern"] .pk-stat li + li::before { content: ""; position: absolute; top: 0; left: 16px; right: 0; height: 1px; background: var(--lg-sep); }
html[data-ui="modern"] .pk-stat__g { font: 650 14.5px/1.3 var(--lg-font); text-decoration: none; overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-stat__n { display: flex; flex-direction: column; font: 600 11px/1.2 var(--lg-font); color: var(--lg-text-3); }
html[data-ui="modern"] .pk-stat__n b { font: 700 20px/1.1 var(--lg-font); color: var(--lg-text); font-variant-numeric: tabular-nums; }
html[data-ui="modern"] .pk-stat__n.is-bad b { color: var(--lg-bad); }
html[data-ui="modern"] .pk-stat__why { grid-column: 1 / -1; display: flex; flex-direction: column; gap: 2px; font: 400 12px/1.4 var(--lg-font); color: var(--lg-text-2); overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-k { font: 600 10.5px/1.2 var(--lg-font); letter-spacing: .07em; text-transform: uppercase; color: var(--lg-text-3); }
@media (max-width: 640px) {
    html[data-ui="modern"] .pk-stage { grid-template-columns: 32px minmax(0, 1fr); gap: 10px; }
    html[data-ui="modern"] .pk-stage__node { width: 32px; height: 32px; font-size: 13px; }
    html[data-ui="modern"] .pk-stage::before { left: 15px; top: 32px; }
    html[data-ui="modern"] .pk-sheet { padding: 16px; }
    html[data-ui="modern"] .pk-stat li { grid-template-columns: repeat(3, 1fr); }
    html[data-ui="modern"] .pk-stat__g { grid-column: 1 / -1; }
}
@media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .pk-stage, html[data-ui="modern"] .pk-stage::before { animation: none !important; } html[data-ui="modern"] .pk-gchip > span { transition: none; } }
</style>
