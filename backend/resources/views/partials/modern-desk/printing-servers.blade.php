{{--
    Modern view, Printing > Print servers: "The rack". Every print server is a rack unit: an LED (green = answers, red = does not answer, gray = turned off),
    the name and address on the left, what DMS can do with its queues in the middle, the printer count and the Edit / Test links on the right.
    Same routes, permission checks ($can['integrations']) and error explanations as the classic table, which stays underneath (data-pk-classic).
    Reads $servers, $can and $noServer.
--}}
@include('partials.modern-desk.printing-kit')
<div class="mu-only pk" data-pk-servers>
    <div class="pk-bar" style="--i: 0">
        <p class="pk-bar__sum"><b>{{ $servers->count() }}</b> <span>Servers</span></p>
        @if ($can['integrations'])
            <div class="pk-bar__act">
                <a class="pk-btn pk-btn--primary pk-btn--sm" href="{{ route('admin.integrations.create', ['connector' => 'cups', 'return' => 'printing-servers']) }}">+ Add a CUPS server</a>
                <a class="pk-btn pk-btn--sm" href="{{ route('admin.integrations.create', ['connector' => 'smb_print_server', 'return' => 'printing-servers']) }}">+ Add a Samba or Windows print server</a>
            </div>
        @endif
    </div>
    @if ($servers->isEmpty())
        <div class="pk-empty mu-lg" style="--i: 1">
            <h3>No print server yet.</h3>
            <p>DMS does not install one: connect the CUPS or Samba server your organization already runs.</p>
            @if ($noServer)<p>You said you only use direct network printers.</p>@endif
        </div>
    @else
        <ol class="pk-rack" style="--i: 1" data-pk-rack>
            @foreach ($servers as $s)
                @php
                    $pkOff = ! $s['instance']->enabled;
                    $pkErr = (! $pkOff && ! $s['answers'] && $s['error'] !== '') ? \App\Support\IntegrationErrorText::explain((string) $s['error']) : null;
                    $pkEdit = route('admin.integrations.edit', ['id' => $s['instance']->id, 'return' => 'printing-servers']);
                @endphp
                <li class="pk-unit mu-lg" style="--k: {{ $loop->index }}" data-pk-server="{{ $s['instance']->id }}">
                    <span class="pk-unit__led pk-led {{ $pkOff ? '' : ($s['answers'] ? 'pk-led--ok' : 'pk-led--bad') }}" aria-hidden="true"></span>
                    <div class="pk-unit__id">
                        <p class="pk-unit__name" @if (! \App\Services\Printing\PrintStatusText::isDefaultServerName($s['instance']->name)) translate="no" @endif>{{ \App\Services\Printing\PrintStatusText::serverName($s['instance']->name) }}</p>
                        <p class="pk-unit__sub"><span class="pk-chip">{{ $s['instance']->connector === 'cups' ? 'CUPS' : 'Samba or Windows' }}</span> <span translate="no">{{ $s['host'] }}</span></p>
                    </div>
                    <div class="pk-unit__state">
                        @if ($pkOff)
                            <strong>Turned off</strong>
                            <span>Turned off: test it, then turn it on.</span>
                            @if ($can['integrations'])<a href="{{ $pkEdit }}">Open it to test the connection</a>@endif
                        @elseif ($s['answers'])
                            <strong>Answers</strong>
                        @else
                            <strong>Does not answer</strong>
                            @if ($pkErr)<span>{{ $pkErr['plain'] }}</span>
                                @if ($pkErr['detail'] && $pkErr['detail'] !== $pkErr['plain'])<details><summary>Technical detail</summary><code translate="no">{{ $pkErr['detail'] }}</code></details>@endif
                            @endif
                            @if ($can['integrations'])<a href="{{ $pkEdit }}">Test the connection</a>@endif
                        @endif
                    </div>
                    <div class="pk-unit__queues" data-queue-reason-modern="{{ $s['reason'] }}"><span class="pk-k">Can DMS import queues?</span> @include('admin.printing.partials.queue-reason', ['s' => $s, 'can' => $can])</div>
                    <div class="pk-unit__count"><b>{{ $s['printers'] }}</b><span>Printers</span></div>
                    @if ($can['integrations'])<a class="pk-btn pk-btn--sm pk-unit__edit" href="{{ $pkEdit }}">Edit</a>@endif
                </li>
            @endforeach
        </ol>
    @endif
    <p class="pk-note" style="--i: 2">Turning a server off or removing it never removes printers from PCs. A server that printers still use cannot be deleted.</p>
</div>
<style>
html[data-ui="modern"] .pk-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
html[data-ui="modern"] .pk-bar__sum { margin: 0; font: 400 13.5px/1 var(--lg-font); color: var(--lg-text-2); }
html[data-ui="modern"] .pk-bar__sum b { font: 700 28px/1 var(--lg-font); letter-spacing: -.03em; color: var(--lg-text); margin-right: 6px; }
html[data-ui="modern"] .pk-bar__act { display: flex; gap: 8px; flex-wrap: wrap; }
html[data-ui="modern"] .pk-rack { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
html[data-ui="modern"] .pk-unit { position: relative; display: grid; grid-template-columns: auto minmax(0, 1.2fr) minmax(0, 1.3fr) minmax(0, 1.2fr) auto auto; gap: 8px 18px; align-items: center; padding: 16px 20px 16px 22px; border-radius: var(--lg-r-lg); animation: pk-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--k, 0) * 70ms + .1s); }
html[data-ui="modern"] .pk-unit::before { content: ""; position: absolute; left: 0; top: 14px; bottom: 14px; width: 3px; border-radius: 3px; background: repeating-linear-gradient(to bottom, rgba(255, 255, 255, .5) 0 4px, transparent 4px 8px); opacity: .5; }
html[data-ui="modern"] .pk-unit__name { margin: 0; font: 700 17px/1.25 var(--lg-font); letter-spacing: -.02em; overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-unit__sub { margin: 4px 0 0; display: flex; gap: 8px; flex-wrap: wrap; align-items: center; font: 400 12.5px/1.3 var(--lg-font); color: var(--lg-text-2); overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-unit__state, html[data-ui="modern"] .pk-unit__queues { display: flex; flex-direction: column; gap: 3px; font: 400 12.5px/1.4 var(--lg-font); color: var(--lg-text-2); min-width: 0; overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-unit__state strong { font: 650 14px/1.3 var(--lg-font); color: var(--lg-text); }
html[data-ui="modern"] .pk-unit__state a, html[data-ui="modern"] .pk-unit__queues a { color: var(--lg-text); }
html[data-ui="modern"] .pk-unit__queues span { color: var(--lg-text-2) !important; }
html[data-ui="modern"] .pk-unit__queues .pk-k { font: 600 10.5px/1.2 var(--lg-font); letter-spacing: .07em; text-transform: uppercase; color: var(--lg-text-3) !important; }
html[data-ui="modern"] .pk-unit__state code { word-break: break-all; font-size: 11.5px; }
html[data-ui="modern"] .pk-unit__count { text-align: center; }
html[data-ui="modern"] .pk-unit__count b { display: block; font: 700 26px/1 var(--lg-font); letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
html[data-ui="modern"] .pk-unit__count span { font: 600 11px/1.2 var(--lg-font); color: var(--lg-text-3); }
/* the sections under the rack keep their markup and take the same glass groups */
html[data-ui="modern"] [data-queues], html[data-ui="modern"] [data-server-setup], html[data-ui="modern"] [data-windows-shares-card] { border-radius: var(--lg-r-xl); }
html[data-ui="modern"] [data-printing-page] :is([data-queues], [data-server-setup], [data-windows-shares-card]) :is(div.rounded-xl, form.rounded-lg) { border-radius: var(--lg-r-lg) !important; background: rgba(255, 255, 255, .05); border-color: var(--lg-border) !important; }
html[data-ui="modern"] [data-printing-page] :is([data-queues], [data-server-setup], [data-windows-shares-card]) :is(input:not([type="checkbox"]):not([type="radio"]), select, textarea) { border-radius: 12px; border: 1px solid var(--lg-border); background: rgba(0, 0, 0, .22); color: var(--lg-text); padding: 8px 12px; }
html[data-ui="modern"] [data-printing-page] :is([data-queues], [data-server-setup], [data-windows-shares-card]) :is(.text-slate-600, .text-slate-500, .text-slate-700, .text-slate-900) { color: var(--lg-text-2) !important; }
html[data-ui="modern"] [data-printing-page] :is([data-queues], [data-server-setup], [data-windows-shares-card]) :is(h3, h4, .font-medium, .font-semibold) { color: var(--lg-text); }
html[data-ui="modern"] [data-printing-page] :is([data-queues], [data-server-setup]) :is(.text-rose-900, .text-emerald-800) { color: var(--lg-text) !important; }
@media (max-width: 980px) {
    html[data-ui="modern"] .pk-unit { grid-template-columns: auto minmax(0, 1fr) auto; }
    html[data-ui="modern"] .pk-unit__state, html[data-ui="modern"] .pk-unit__queues { grid-column: 2 / -1; }
    html[data-ui="modern"] .pk-unit__count { text-align: right; }
}
@media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .pk-unit { animation: none !important; } }
</style>
