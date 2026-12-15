{{-- Remote support section of the device page. Self-contained: shown only to people who may view remote support. --}}
@php
    $rmUser = auth()->user();
    $rmOn = $rmUser && isset($device) && $rmUser->hasPermission('remote.view');
    if ($rmOn) {
        $rmProviders = app(\App\Services\Remote\RemoteProviders::class);
        $rmAvailable = $rmProviders->available();
        $rmLinks = \App\Models\Remote\RemoteDeviceLink::query()->where('device_id', $device->id)->get()->keyBy('provider');
        $rmRecent = \App\Models\Remote\RemoteSession::query()->where('device_id', $device->id)->latest('created_at')->limit(3)->get();
        $rmPolicy = app(\App\Services\Remote\RemotePolicyService::class)->effectiveFor($device);
        $rmCanStart = $rmUser->hasPermission('remote.start');
        $rmUsable = [];
        foreach ($rmAvailable as $pid => $a) {
            $l = $rmLinks[$pid] ?? null;
            if ($l && $l->status === 'confirmed') { foreach ($a['methods'] as $mk => $ml) { $rmUsable[$pid.'|'.$mk] = \App\Services\Remote\RemoteProviders::PROVIDERS[$pid].': '.$ml; } }
        }
    }
@endphp
@if ($rmOn)
    <div class="device-detail-subpanel mt-4 rounded-xl border border-slate-200 bg-white p-3" id="remote-card" data-remote-card>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="flex items-center gap-2 text-sm font-semibold text-slate-800"><x-icon name="monitor-up" :size="16" /><span>Remote support</span></p>
            <a class="text-xs underline" href="{{ route('admin.remote.sessions') }}">All sessions</a>
        </div>
        <p class="mt-1 text-xs text-slate-600">Rule for this computer: {{ \App\Services\Remote\RemoteRules::MODES[$rmPolicy['mode']] }}@if ($rmPolicy['require_approval']), you confirm with your password @endif, up to {{ $rmPolicy['max_minutes'] }} minutes.</p>
        @if ($rmAvailable === [])
            <p class="mt-2 text-xs text-slate-600">No remote tool is switched on. DMS does not include one; install MeshCentral or Guacamole yourself and add it under Settings, Integrations.</p>
        @elseif ($rmCanStart)
            @if ($rmUsable !== [])
                <form method="post" action="{{ route('admin.remote.sessions.store', ['deviceId' => $device->id]) }}" class="mt-2 grid gap-2 md:grid-cols-3" data-remote-start>
                    @csrf
                    <label class="text-xs text-slate-600">How
                        <select name="choice" class="w-full rounded border border-slate-300 px-2 py-1 text-sm" onchange="var p=this.value.split('|');this.form.provider.value=p[0];this.form.method.value=p[1];">
                            @foreach ($rmUsable as $k => $t)<option value="{{ $k }}">{{ $t }}</option>@endforeach
                        </select></label>
                    <input type="hidden" name="provider" value="{{ explode('|', array_key_first($rmUsable))[0] }}"><input type="hidden" name="method" value="{{ explode('|', array_key_first($rmUsable))[1] }}">
                    <label class="text-xs text-slate-600 md:col-span-2">Reason (required, shown to the person at the PC and kept in the audit log)<input name="reason" required minlength="5" maxlength="500" class="w-full rounded border border-slate-300 px-2 py-1 text-sm" placeholder="Printer will not install, ticket 1234"></label>
                    @if ($rmPolicy['require_approval'] && auth()->user()?->hasPermission('remote.unattended'))<x-ui.confirm-password class="md:col-span-3" />@endif
                    <div class="md:col-span-3"><button class="ds-btn ds-btn--primary" type="submit">Remote support</button></div>
                </form>
            @else
                <x-ui.alert tone="warning" class="mt-2">Link this computer to a remote tool below before you can connect.</x-ui.alert>
            @endif
            <div class="mt-3 grid gap-2 md:grid-cols-3">
                @foreach (array_keys(\App\Services\Remote\RemoteProviders::PROVIDERS) as $pid)
                    @continue(! isset($rmAvailable[$pid]))
                    @php $l = $rmLinks[$pid] ?? null; @endphp
                    <form method="post" action="{{ route('admin.remote.links.save', ['deviceId' => $device->id]) }}" class="rounded-lg border border-slate-200 p-2 text-xs text-slate-600" data-link-form="{{ $pid }}">
                        @csrf<input type="hidden" name="provider" value="{{ $pid }}">
                        <p class="font-medium text-slate-800">{{ \App\Services\Remote\RemoteProviders::PROVIDERS[$pid] }} @if ($l) <span class="font-normal">({{ $l->status === 'confirmed' ? 'linked' : 'suggested, confirm on the Computer links page' }})</span>@endif</p>
                        @if ($pid === 'guacamole')
                            <label>Address as Guacamole reaches it<input name="host" value="{{ $l?->settings['host'] ?? $device->hostname }}" class="w-full rounded border border-slate-300 px-2 py-1"></label>
                            <label>Port (empty = default)<input name="port" type="number" value="{{ $l?->settings['port'] ?? '' }}" class="w-full rounded border border-slate-300 px-2 py-1"></label>
                        @else
                            <label>{{ $pid === 'rustdesk' ? 'RustDesk ID' : 'MeshCentral device id (node//...)' }}<input name="external_id" value="{{ $l?->external_id }}" class="w-full rounded border border-slate-300 px-2 py-1"></label>
                        @endif
                        <button class="ds-btn ds-btn--secondary ds-btn--sm mt-2" type="submit">Save link</button>
                    </form>
                @endforeach
            </div>
        @endif
        @if ($rmRecent->isNotEmpty())
            <ul class="mt-3 divide-y divide-slate-100 text-xs text-slate-600">
                @foreach ($rmRecent as $s)<li class="py-1"><a class="underline" href="{{ route('admin.remote.sessions.show', ['id' => $s->id]) }}">{{ $s->created_at?->format('Y-m-d H:i') }}</a>: {{ ucfirst($s->provider) }} {{ $s->method }}, {{ str_replace('_', ' ', $s->status) }}</li>@endforeach
            </ul>
        @endif
    </div>
@endif
