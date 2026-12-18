@php
    $specs = (array) ($asset->specs ?? []);
    $types = ['created' => 'sky', 'inventory' => 'violet', 'assigned' => 'emerald', 'unassigned' => 'slate', 'moved' => 'indigo', 'status' => 'amber', 'repair' => 'orange', 'maintenance' => 'orange', 'retired' => 'slate', 'disposed' => 'rose'];
@endphp
<x-assets.page :title="$asset->asset_tag.' '.($asset->name ? '- '.$asset->name : '')" description="Life history of this equipment" help="One record for the whole life of this equipment: what it is, who has it, where it is, what it cost and everything that happened to it.">
    {{-- Modern view only: the product sheet (partials/modern-desk/assets-asset); it hides the classic blocks marked data-ashow-classic. --}}
    @include('partials.modern-desk.assets-kit')
    @include('partials.modern-desk.assets-asset')
    <section class="grid gap-4 lg:grid-cols-3" data-ashow-classic>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2" data-asset-summary>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-lg font-semibold text-slate-900">Details</h3>
                <span class="flex flex-wrap gap-2">
                    <a class="pr-btn pr-btn-secondary pr-btn-sm" href="{{ route('admin.assets.register.label', ['assetId' => $asset->id]) }}" target="_blank" rel="noopener">Print label</a>
                    @if ($can['manage'])<a class="pr-btn pr-btn-sm" href="{{ route('admin.assets.register.edit', ['assetId' => $asset->id]) }}">Edit</a>@endif
                </span>
            </div>
            <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm md:grid-cols-2">
                <div><dt class="text-xs text-slate-500">Status</dt><dd><span>{{ \App\Models\Assets\Asset::STATUSES[$asset->status] ?? $asset->status }}</span>@if ($asset->condition) &middot; <span>Physical condition:</span> <span>{{ \App\Models\Assets\Asset::CONDITIONS[$asset->condition] ?? $asset->condition }}</span>@endif</dd></div>
                <div><dt class="text-xs text-slate-500">Kind</dt><dd>{{ \App\Models\Assets\Asset::KINDS[$asset->kind] ?? $asset->kind }}</dd></div>
                <div><dt class="text-xs text-slate-500">Manufacturer and model</dt><dd>@if (trim($asset->manufacturer.' '.$asset->model) !== '')<span translate="no">{{ trim($asset->manufacturer.' '.$asset->model) }}</span>@else<span>not recorded</span>@endif</dd></div>
                <div><dt class="text-xs text-slate-500">Serial number</dt><dd>@if ($asset->serial_number)<span translate="no">{{ $asset->serial_number }}</span>@else<span>not recorded</span>@endif</dd></div>
                <div><dt class="text-xs text-slate-500">Assigned to</dt><dd>@if ($asset->assigned_directory_user_id)<a class="text-skyline underline" href="{{ Route::has('admin.directory.users.show') ? route('admin.directory.users.show', ['userId' => $asset->assigned_directory_user_id]) : route('admin.directory.index') }}"><span translate="no">{{ $asset->assigned_label }}</span></a>@elseif ($asset->assigned_label)<span translate="no">{{ $asset->assigned_label }}</span>@else<span>nobody</span>@endif</dd></div>
                <div><dt class="text-xs text-slate-500">Location</dt><dd>@if ($asset->locationLabel())<span translate="no">{{ $asset->locationLabel() }}</span>@else<span>not recorded</span>@endif</dd></div>
                <div><dt class="text-xs text-slate-500">Purchase</dt><dd>@if ($asset->supplier)<span translate="no">{{ $asset->supplier }}</span>@else<span>supplier not recorded</span>@endif @if ($asset->purchase_date)&middot; <span translate="no">{{ $asset->purchase_date->toDateString() }}</span>@endif @if ($asset->purchase_cost !== null)&middot; <span translate="no">{{ $asset->purchase_cost }} {{ $asset->currency }}</span>@endif @if ($asset->invoice_ref)&middot; <span>Invoice:</span> <span translate="no">{{ $asset->invoice_ref }}</span>@endif</dd></div>
                <div><dt class="text-xs text-slate-500">Warranty</dt><dd>@if ($asset->warranty_end)<span>until {{ $asset->warranty_end->toDateString() }}</span>@else<span>not recorded</span>@endif @if ($asset->warranty_provider)(<span translate="no">{{ $asset->warranty_provider }}</span>)@endif</dd></div>
                @if ($asset->notes)<div class="md:col-span-2"><dt class="text-xs text-slate-500">Notes</dt><dd class="whitespace-pre-line" translate="no">{{ $asset->notes }}</dd></div>@endif
            </dl>
            @if ($asset->device)
                <div class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm" data-asset-inventory>
                    <p class="font-medium text-slate-900"><span>Managed device:</span> <a class="text-skyline underline" href="{{ route('admin.devices.show', ['deviceId' => $asset->device_id]) }}" translate="no">{{ $asset->device->hostname }}</a></p>
                    <p class="mt-1 text-slate-600">
                        @foreach (['cpu' => 'CPU', 'ram_gb' => 'RAM GB', 'disk_gb' => 'Disk GB', 'os' => 'OS', 'bios' => 'BIOS'] as $k => $l)@if (isset($specs[$k]))<span class="mr-3"><span>{{ $l }}:</span> <span translate="no">{{ $specs[$k] }}</span></span>@endif @endforeach
                        @if (! empty($specs['macs']))<span><span>MAC:</span> <span translate="no">{{ implode(', ', $specs['macs']) }}</span></span>@endif
                    </p>
                    <p class="mt-1 text-xs text-slate-500"><span>Filled from the agent inventory.</span>@if ($asset->last_inventory_at) <span>Last inventory:</span> <span translate="no">{{ $asset->last_inventory_at->toDateTimeString() }}</span>@endif</p>
                </div>
            @endif
        </div>
        <div class="space-y-4">
            @if ($can['manage'])
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-slate-900">Record repair or maintenance</h3>
                    <form method="post" action="{{ route('admin.assets.register.service', ['assetId' => $asset->id]) }}" class="mt-2 space-y-2" data-service-form>
                        @csrf
                        <select name="type" class="pr-field w-full"><option value="repair">Repair</option><option value="maintenance">Maintenance</option><option value="note">Note</option></select>
                        <select name="outcome" class="pr-field w-full"><option value="none">No status change</option><option value="started">Repair started (status: in repair)</option><option value="completed">Repair completed (back in service)</option></select>
                        <input class="pr-field w-full" name="summary" required maxlength="500" placeholder="What was done or found">
                        <button class="pr-btn pr-btn-sm" type="submit">Add to history</button>
                    </form>
                </div>
                @if (! in_array($asset->status, ['retired', 'disposed'], true))
                    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                        <h3 class="font-semibold text-slate-900">Retire</h3>
                        <form method="post" action="{{ route('admin.assets.register.retire', ['assetId' => $asset->id]) }}" class="mt-2 space-y-2" data-retire-form onsubmit="return confirm('Retire or dispose of this asset? It leaves active use and the change is recorded in its history.');">
                            @csrf
                            <select name="final" class="pr-field w-full"><option value="retired">Retired (kept)</option><option value="disposed">Disposed</option></select>
                            <input class="pr-field w-full" name="method" maxlength="120" placeholder="Disposal method (recycled, sold, returned)">
                            <input class="pr-field w-full" name="note" maxlength="300" placeholder="Note">
                            <button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Retire this asset</button>
                        </form>
                    </div>
                @endif
            @endif
            @if (\App\Services\Assets\ReplacementPlanner::class)
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-slate-900">Tickets</h3>
                    <ul class="mt-2 space-y-1 text-sm">
                        @forelse ($tickets as $t)<li><a class="text-skyline underline" href="{{ route('admin.helpdesk.show', ['ticketId' => $t->id]) }}">{{ $t->reference() }}</a> <span translate="no">{{ $t->subject }}</span> <span class="text-xs text-slate-500">({{ \App\Models\Helpdesk\Ticket::statusLabel($t->status) }})</span></li>@empty<li class="text-slate-500">No tickets for this asset.</li>@endforelse
                    </ul>
                    @if (auth()->user()->hasPermission('helpdesk.work'))<a class="pr-btn pr-btn-secondary pr-btn-sm mt-2 inline-block" href="{{ route('admin.helpdesk.create', ['asset' => $asset->id]) }}">New ticket for this asset</a>@endif
                </div>
            @endif
        </div>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-asset-history data-ashow-classic>
        <h3 class="text-lg font-semibold text-slate-900">History</h3>
        <p class="text-xs text-slate-500">Append-only: entries cannot be edited or deleted.</p>
        <ol class="mt-3 space-y-2 text-sm">
            @foreach ($events as $e)
                <li class="flex flex-wrap items-start gap-2 border-b border-slate-100 pb-2" data-asset-event data-event-type="{{ $e->type }}">
                    <x-protection.badge :tone="$types[$e->type] ?? 'slate'">{{ ['created' => 'Created', 'linked' => 'Linked', 'inventory' => 'Inventory', 'assigned' => 'Assigned', 'unassigned' => 'Unassigned', 'moved' => 'Moved', 'status' => 'Status', 'condition' => 'Condition', 'purchase' => 'Purchase', 'note' => 'Note', 'repair' => 'Repair', 'maintenance' => 'Maintenance', 'retired' => 'Retired', 'disposed' => 'Disposed'][$e->type] ?? ucfirst(str_replace('_', ' ', (string) $e->type)) }}</x-protection.badge>
                    <span class="flex-1">@include('admin.assets.partials.event-summary', ['event' => $e])</span>
                    <span class="text-xs text-slate-500"><span translate="no">{{ $e->occurred_at->toDateTimeString() }}</span> <span>by</span> <span translate="no">{{ $e->actor_label }}</span></span>
                </li>
            @endforeach
        </ol>
    </section>
</x-assets.page>
