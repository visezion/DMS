@php
    $canLogon = (bool) auth()->user()?->hasPermission('identity.logon.view');
    $logonHealth = $canLogon ? \App\Services\Identity\Logon\LogonJobService::healthOf($device) : null;
    $logonEvents = $canLogon
        ? \App\Models\Identity\IdentityLogonEvent::query()->where(fn ($q) => $q->where('device_id', $device->id)->orWhere('computer', $device->hostname))->orderByDesc('at')->limit(5)->get()
        : collect();
    $logonOk = \App\Services\Identity\Logon\LogonEventService::SUCCESS_RESULTS;
    // A computer the agent reports as not domain-joined gets the join command right here (the tile cannot be installed before).
    $logonJoin = $canLogon && \App\Services\Identity\Logon\LogonJobService::domainJoinedOf($device) === false
        ? app(\App\Services\Identity\Logon\LogonServiceManager::class)->domainJoin()
        : null;
@endphp
@if ($canLogon && ($logonHealth || $logonEvents->isNotEmpty() || \Illuminate\Support\Facades\Route::has('admin.identity.logon.activity')))
    <x-ui.card title="Windows sign-in" icon="key-round" description="Sign-in tile health and the last attempts on this computer." data-logon-device-card>
        @if ($logonHealth)
            <ul class="text-sm space-y-1" data-logon-health>
                <li>Installed: <strong>{{ ! empty($logonHealth['installed']) ? 'yes' : 'no' }}</strong>@if (! empty($logonHealth['version'])) (version {{ $logonHealth['version'] }})@endif</li>
                <li>Tile registered: {{ ! empty($logonHealth['provider_registered']) ? 'yes' : 'no' }} | Service running: {{ ! empty($logonHealth['service_running']) ? 'yes' : 'no' }} | Service reachable: {{ ! empty($logonHealth['bridge_reachable']) ? 'yes' : 'no' }}</li>
                @if (! empty($logonHealth['last_result']))<li>Last result: {{ $logonHealth['last_result'] }}@if (isset($logonHealth['last_latency_ms'])) ({{ (int) $logonHealth['last_latency_ms'] }} ms)@endif</li>@endif
                @if (! empty($logonHealth['crash_unregistered']))<li><x-ui.badge tone="danger" label="Tile removed after repeated crashes" /></li>@endif
            </ul>
        @else
            <p class="text-sm">This computer has not reported Windows sign-in health.</p>
        @endif
        @if ($logonJoin)
            <div class="mt-3" data-logon-device-join>
                <p class="text-sm"><x-ui.badge tone="warning" label="Not joined to the domain" /> Organization sign-in needs this computer in the domain first.</p>
                <div class="mt-2">@include('admin.identity.logon.partials.domain-join', ['domainJoin' => $logonJoin, 'joinId' => 'domain-join-'.$device->id])</div>
            </div>
        @endif
        @if ($logonEvents->isNotEmpty())
            <ul class="ds-list mt-3" data-logon-events>
                @foreach ($logonEvents as $e)
                    <li><span>{{ $e->at->format('Y-m-d H:i') }} {{ $e->username }}</span> <x-ui.badge :tone="in_array($e->result, $logonOk, true) ? 'success' : 'danger'" :label="str_replace('_', ' ', $e->result)" /></li>
                @endforeach
            </ul>
        @endif
        <p class="mt-2"><x-ui.button size="sm" variant="ghost" :href="route('admin.identity.logon.activity', ['computer' => $device->hostname])">All attempts on this computer</x-ui.button></p>
    </x-ui.card>
@endif
