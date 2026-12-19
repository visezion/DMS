{{--
    Modern view, Assets > Asset register > one asset ("the product sheet"): a hero with the tag and the state, a warranty meter, spec sheet as
    inset grouped lists, an action dock (print label, edit, repair or maintenance, retire, tickets) and the append-only history as a vertical
    timeline whose line draws itself. Included by admin/assets/register/show.blade.php; reads $asset, $events, $tickets, $can and $specs
    from that view. Same forms, routes, fields and the retire confirmation as the classic page, which stays in the page (data-ashow-classic).
--}}
@php
    $apS = (array) ($asset->specs ?? []);
    $apStatus = \App\Models\Assets\Asset::STATUSES[$asset->status] ?? $asset->status;
    $apTone = match ($asset->status) { 'deployed' => 'ok', 'in_repair' => 'warn', default => '' };
    $apWar = null; $apWarPct = 0;
    if ($asset->warranty_end) {
        $apWar = $asset->warranty_end->isPast() ? 'bad' : ($asset->warranty_end->lte(now()->addDays(60)) ? 'warn' : 'ok');
        $apFrom = $asset->purchase_date ?? $asset->created_at;
        $apSpan = max(1, $apFrom ? $apFrom->diffInDays($asset->warranty_end, false) : 1);
        $apLeft = max(0, now()->diffInDays($asset->warranty_end, false));
        $apWarPct = $asset->warranty_end->isPast() ? 0 : (int) min(100, round(100 * $apLeft / $apSpan));
    }
    $apHeroTitle = trim((string) $asset->name) !== '' ? $asset->name : trim($asset->manufacturer.' '.$asset->model);
    $apLabels = ['created' => 'Created', 'linked' => 'Linked', 'inventory' => 'Inventory', 'assigned' => 'Assigned', 'unassigned' => 'Unassigned', 'moved' => 'Moved', 'status' => 'Status', 'condition' => 'Condition', 'purchase' => 'Purchase', 'note' => 'Note', 'repair' => 'Repair', 'maintenance' => 'Maintenance', 'retired' => 'Retired', 'disposed' => 'Disposed'];
    $apEvTone = ['repair' => 'warn', 'maintenance' => 'warn', 'status' => 'warn', 'disposed' => 'bad', 'assigned' => 'ok', 'created' => 'ok'];
@endphp
<section class="mu-only mu-ak mu-aprod" data-mu-desk="assets-asset" aria-label="Asset">
    <a class="mu-aprod-back" href="{{ route('admin.assets.register') }}"><x-icon name="arrow-left" :size="14" /> <span>Asset register</span></a>

    <header class="mu-aprod-hero mu-lg" style="--i: 0">
        <div class="mu-aprod-tagwrap">
            <span class="mu-aprod-tag" translate="no">{{ $asset->asset_tag }}</span>
            <span class="mu-ak-pill"><i class="mu-ak-dot" data-s="{{ $apTone }}"></i> <span>{{ $apStatus }}</span></span>
            @if ($asset->condition)<span class="mu-ak-pill"><span>Physical condition:</span> <span>{{ \App\Models\Assets\Asset::CONDITIONS[$asset->condition] ?? $asset->condition }}</span></span>@endif
        </div>
        <h2 class="mu-ak-title" translate="no">{{ $apHeroTitle !== '' ? $apHeroTitle : $asset->asset_tag }}</h2>
        <p class="mu-ak-sub"><span>{{ \App\Models\Assets\Asset::KINDS[$asset->kind] ?? $asset->kind }}</span> @if ($asset->serial_number)<i aria-hidden="true">/</i> <span translate="no">{{ $asset->serial_number }}</span>@endif</p>
        <div class="mu-aprod-dock">
            <a class="mu-ak-btn" href="{{ route('admin.assets.register.label', ['assetId' => $asset->id]) }}" target="_blank" rel="noopener"><x-icon name="printer" :size="15" /> <span>Print label</span></a>
            @if ($can['manage'])<a class="mu-ak-btn mu-ak-btn--primary" href="{{ route('admin.assets.register.edit', ['assetId' => $asset->id]) }}"><x-icon name="pencil" :size="15" /> <span>Edit</span></a>@endif
            @if ($asset->device_id)<a class="mu-ak-btn" href="{{ route('admin.devices.show', ['deviceId' => $asset->device_id]) }}"><x-icon name="monitor" :size="15" /> <span>Managed device:</span> <b translate="no">{{ $asset->device?->hostname }}</b></a>@endif
        </div>
        @if ($apWar)
            <div class="mu-aprod-war" data-s="{{ $apWar }}">
                <div class="mu-aprod-war__t"><span>Warranty</span> <b><span>until</span> <span translate="no">{{ $asset->warranty_end->toDateString() }}</span></b>@if ($asset->warranty_provider) <span translate="no">({{ $asset->warranty_provider }})</span>@endif</div>
                <div class="mu-aprod-meter" role="img" aria-label="{{ $apWarPct }}%"><i style="--w: {{ $apWarPct }}%"></i></div>
            </div>
        @endif
    </header>

    <div class="mu-aprod-cols">
        <div class="mu-aprod-main">
            <article class="mu-ak-glass mu-lg" style="--i: 1" data-asset-summary>
                <h3>Details</h3>
                <dl class="mu-ak-group">
                    <div><dt>Status</dt><dd>{{ $apStatus }}</dd></div>
                    <div><dt>Kind</dt><dd>{{ \App\Models\Assets\Asset::KINDS[$asset->kind] ?? $asset->kind }}</dd></div>
                    <div><dt>Manufacturer and model</dt><dd>@if (trim($asset->manufacturer.' '.$asset->model) !== '')<span translate="no">{{ trim($asset->manufacturer.' '.$asset->model) }}</span>@else<span>not recorded</span>@endif</dd></div>
                    <div><dt>Serial number</dt><dd>@if ($asset->serial_number)<span translate="no">{{ $asset->serial_number }}</span>@else<span>not recorded</span>@endif</dd></div>
                    <div><dt>Assigned to</dt><dd>@if ($asset->assigned_directory_user_id)<a href="{{ Route::has('admin.directory.users.show') ? route('admin.directory.users.show', ['userId' => $asset->assigned_directory_user_id]) : route('admin.directory.index') }}"><span translate="no">{{ $asset->assigned_label }}</span></a>@elseif ($asset->assigned_label)<span translate="no">{{ $asset->assigned_label }}</span>@else<span>nobody</span>@endif</dd></div>
                    <div><dt>Location</dt><dd>@if ($asset->locationLabel())<span translate="no">{{ $asset->locationLabel() }}</span>@else<span>not recorded</span>@endif</dd></div>
                    <div><dt>Purchase</dt><dd>@if ($asset->supplier)<span translate="no">{{ $asset->supplier }}</span>@else<span>supplier not recorded</span>@endif @if ($asset->purchase_date)&middot; <span translate="no">{{ $asset->purchase_date->toDateString() }}</span>@endif @if ($asset->purchase_cost !== null)&middot; <span translate="no">{{ $asset->purchase_cost }} {{ $asset->currency }}</span>@endif @if ($asset->invoice_ref)&middot; <span>Invoice:</span> <span translate="no">{{ $asset->invoice_ref }}</span>@endif</dd></div>
                    <div><dt>Warranty</dt><dd>@if ($asset->warranty_end)<span>until {{ $asset->warranty_end->toDateString() }}</span>@else<span>not recorded</span>@endif @if ($asset->warranty_provider)(<span translate="no">{{ $asset->warranty_provider }}</span>)@endif</dd></div>
                    @if ($asset->notes)<div class="mu-aprod-notes"><dt>Notes</dt><dd translate="no">{{ $asset->notes }}</dd></div>@endif
                </dl>
                @if ($asset->device)
                    <div class="mu-aprod-inv" data-asset-inventory>
                        <p class="mu-ak-eyebrow"><span>Managed device:</span> <a href="{{ route('admin.devices.show', ['deviceId' => $asset->device_id]) }}" translate="no">{{ $asset->device->hostname }}</a></p>
                        <ul class="mu-aprod-chips">
                            @foreach (['cpu' => 'CPU', 'ram_gb' => 'RAM GB', 'disk_gb' => 'Disk GB', 'os' => 'OS', 'bios' => 'BIOS'] as $k => $l)@if (isset($apS[$k]))<li><span>{{ $l }}:</span> <b translate="no">{{ $apS[$k] }}</b></li>@endif @endforeach
                            @if (! empty($apS['macs']))<li><span>MAC:</span> <b translate="no">{{ implode(', ', $apS['macs']) }}</b></li>@endif
                        </ul>
                        <p class="mu-ak-sub"><span>Filled from the agent inventory.</span>@if ($asset->last_inventory_at) <span>Last inventory:</span> <span translate="no">{{ $asset->last_inventory_at->toDateTimeString() }}</span>@endif</p>
                    </div>
                @endif
            </article>

            <article class="mu-ak-glass mu-lg mu-aprod-hist" style="--i: 3" data-asset-history>
                <h3>History</h3>
                <p class="mu-ak-sub">Append-only: entries cannot be edited or deleted.</p>
                <ol class="mu-aprod-line">
                    @foreach ($events as $e)
                        <li data-asset-event data-event-type="{{ $e->type }}" style="--k: {{ min($loop->index, 20) }}">
                            <i class="mu-ak-dot" data-s="{{ $apEvTone[$e->type] ?? '' }}"></i>
                            <div>
                                <p><b>{{ $apLabels[$e->type] ?? ucfirst(str_replace('_', ' ', (string) $e->type)) }}</b> <span class="mu-aprod-ev">@include('admin.assets.partials.event-summary', ['event' => $e])</span></p>
                                <small><span translate="no">{{ $e->occurred_at->toDateTimeString() }}</span> <span>by</span> <span translate="no">{{ $e->actor_label }}</span></small>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </article>
        </div>

        <aside class="mu-aprod-side">
            @if ($can['manage'])
                <article class="mu-ak-glass mu-lg" style="--i: 2">
                    <h3>Record repair or maintenance</h3>
                    <form method="post" action="{{ route('admin.assets.register.service', ['assetId' => $asset->id]) }}" class="mu-aprod-form" data-mu-service-form>
                        @csrf
                        <label class="mu-ak-field"><select name="type"><option value="repair">Repair</option><option value="maintenance">Maintenance</option><option value="note">Note</option></select></label>
                        <label class="mu-ak-field"><select name="outcome"><option value="none">No status change</option><option value="started">Repair started (status: in repair)</option><option value="completed">Repair completed (back in service)</option></select></label>
                        <label class="mu-ak-field"><input name="summary" required maxlength="500" placeholder="What was done or found"></label>
                        <button class="mu-ak-btn mu-ak-btn--primary" type="submit">Add to history</button>
                    </form>
                </article>
                @if (! in_array($asset->status, ['retired', 'disposed'], true))
                    <article class="mu-ak-glass mu-lg" style="--i: 3">
                        <h3>Retire</h3>
                        <form method="post" action="{{ route('admin.assets.register.retire', ['assetId' => $asset->id]) }}" class="mu-aprod-form" data-mu-retire-form onsubmit="return confirm('Retire or dispose of this asset? It leaves active use and the change is recorded in its history.');">
                            @csrf
                            <label class="mu-ak-field"><select name="final"><option value="retired">Retired (kept)</option><option value="disposed">Disposed</option></select></label>
                            <label class="mu-ak-field"><input name="method" maxlength="120" placeholder="Disposal method (recycled, sold, returned)"></label>
                            <label class="mu-ak-field"><input name="note" maxlength="300" placeholder="Note"></label>
                            <button class="mu-ak-btn" type="submit">Retire this asset</button>
                        </form>
                    </article>
                @endif
            @endif
            <article class="mu-ak-glass mu-lg" style="--i: 4">
                <h3>Tickets</h3>
                <ul class="mu-ak-group">
                    @forelse ($tickets as $t)<li><a href="{{ route('admin.helpdesk.show', ['ticketId' => $t->id]) }}"><b>{{ $t->reference() }}</b> <span translate="no">{{ $t->subject }}</span></a> <small>({{ \App\Models\Helpdesk\Ticket::statusLabel($t->status) }})</small></li>@empty<li><span class="k">No tickets for this asset.</span></li>@endforelse
                </ul>
                @if (auth()->user()->hasPermission('helpdesk.work'))<a class="mu-ak-btn mu-ak-btn--sm" href="{{ route('admin.helpdesk.create', ['asset' => $asset->id]) }}"><x-icon name="plus" :size="14" /> <span>New ticket for this asset</span></a>@endif
            </article>
        </aside>
    </div>
</section>

<style>
    html[data-ui="modern"] [data-ashow-classic] { display: none !important; }
    html[data-ui="modern"] .mu-aprod-back { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: var(--lg-text-2); justify-self: start; }
    html[data-ui="modern"] .mu-aprod-hero { display: grid; gap: 12px; padding: 26px 28px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mu-aprod-tagwrap { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    html[data-ui="modern"] .mu-aprod-tag { font: 700 14px ui-monospace, "SF Mono", Consolas, monospace; letter-spacing: .05em; padding: 5px 12px; border-radius: 10px; background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-aprod-dock { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 4px; }
    html[data-ui="modern"] .mu-aprod-war { display: grid; gap: 8px; margin-top: 6px; font-size: 13px; color: var(--lg-text-2); max-width: 520px; }
    html[data-ui="modern"] .mu-aprod-war b { color: var(--lg-text); }
    html[data-ui="modern"] .mu-aprod-meter { height: 8px; border-radius: 99px; background: rgba(0, 0, 0, .35); overflow: hidden; box-shadow: inset 0 1px 2px rgba(0, 0, 0, .4); }
    html[data-ui="modern"] .mu-aprod-meter i { display: block; height: 100%; width: var(--w); border-radius: inherit; background: #f4f4f5; transform-origin: 0 50%; animation: mu-ak-fill 1s var(--lg-spring) .3s backwards; }
    html[data-ui="modern"] .mu-aprod-war[data-s="ok"] .mu-aprod-meter i { background: var(--lg-ok); }
    html[data-ui="modern"] .mu-aprod-war[data-s="warn"] .mu-aprod-meter i { background: var(--lg-warn); }
    html[data-ui="modern"] .mu-aprod-war[data-s="bad"] .mu-aprod-meter i { background: var(--lg-bad); min-width: 4px; }
    html[data-ui="modern"] .mu-aprod-cols { display: grid; grid-template-columns: minmax(0, 1.7fr) minmax(280px, 1fr); gap: 16px; align-items: start; }
    html[data-ui="modern"] .mu-aprod-main, html[data-ui="modern"] .mu-aprod-side { display: grid; gap: 16px; min-width: 0; }
    html[data-ui="modern"] .mu-aprod-main > *, html[data-ui="modern"] .mu-aprod-side > * { animation: mu-ak-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 80ms); }
    html[data-ui="modern"] .mu-aprod .mu-ak-glass { display: grid; gap: 12px; }
    html[data-ui="modern"] .mu-aprod .mu-ak-glass h3 { font-size: 19px; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"] .mu-aprod-notes { flex-direction: column; align-items: flex-start !important; }
    html[data-ui="modern"] .mu-aprod-notes dd { text-align: left !important; white-space: pre-line; font-weight: 500 !important; }
    html[data-ui="modern"] .mu-aprod-inv { display: grid; gap: 8px; padding: 14px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .22); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-aprod-chips { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-aprod-chips li { padding: 4px 10px; border-radius: 99px; font-size: 12px; background: var(--lg-control); color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-aprod-chips b { color: var(--lg-text); }
    html[data-ui="modern"] .mu-aprod-form { display: grid; gap: 10px; }
    html[data-ui="modern"] .mu-aprod-line { position: relative; display: grid; gap: 0; padding-left: 8px; margin-top: 6px; }
    html[data-ui="modern"] .mu-aprod-line::before { content: ""; position: absolute; left: 12px; top: 8px; bottom: 8px; width: 2px; background: linear-gradient(var(--lg-border), var(--lg-sep)); transform-origin: 0 0; animation: mu-aprod-draw 1.2s var(--lg-spring) .3s backwards; }
    @keyframes mu-aprod-draw { from { transform: scaleY(0); } }
    html[data-ui="modern"] .mu-aprod-line li { position: relative; display: flex; gap: 14px; padding: 8px 0 12px; animation: mu-ak-rise .5s var(--lg-spring) backwards; animation-delay: calc(.4s + var(--k, 0) * 40ms); }
    html[data-ui="modern"] .mu-aprod-line .mu-ak-dot { margin-top: 5px; z-index: 1; width: 11px; height: 11px; box-shadow: 0 0 0 4px rgba(20, 20, 24, .85); }
    html[data-ui="modern"] .mu-aprod-line p { font-size: 14px; }
    html[data-ui="modern"] .mu-aprod-line small { font-size: 12px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-aprod-ev { color: var(--lg-text-2); }
    @media (max-width: 980px) { html[data-ui="modern"] .mu-aprod-cols { grid-template-columns: minmax(0, 1fr); } html[data-ui="modern"] .mu-aprod-hero { padding: 20px; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-aprod * { animation: none !important; } }
</style>
