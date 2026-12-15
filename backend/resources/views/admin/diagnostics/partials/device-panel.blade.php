@php
    $dgUser = auth()->user();
    $dgCanView = $dgUser?->hasPermission('devices.read');
    $dgCanRequest = $dgUser?->hasPermission('devices.diagnose');
    if ($dgCanView) {
        $dgList = \App\Models\Diagnostics\DeviceDiagnosis::query()->where('device_id', $device->id)->latest('requested_at')->latest('created_at')->limit(10)->get();
        $dg = $dgList->first();
    }
    $dgTone = ['critical' => 'danger', 'warning' => 'warning', 'info' => 'info', 'ok' => 'success'];
    $dgLabel = ['critical' => 'Serious', 'warning' => 'Warning', 'info' => 'Note', 'ok' => 'All good'];
    $dgRouteLabel = ['admin.agent' => 'Open Agent delivery', 'admin.packages' => 'Open Software packages', 'admin.protection.devices' => 'Open Workstation Protection', 'admin.lockdown.index' => 'Open Application control', 'admin.printing.index' => 'Open Printing'];
    $dgStatusLabel = ['requested' => 'Waiting for the PC', 'received' => 'Done', 'failed' => 'The PC could not answer', 'timed_out' => 'The PC did not answer in time'];
@endphp
@if ($dgCanView)
<div id="diagnose" class="device-detail-panel rounded-2xl bg-white border border-slate-200 p-4 win-panel" data-device-diagnosis>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h4 class="font-semibold flex items-center gap-2 win-section-title"><x-icon name="heart-pulse" :size="16" /> Why is this PC not working?</h4>
        @if ($dgCanRequest)
            <form method="POST" action="{{ route('admin.devices.diagnose', ['deviceId' => $device->id]) }}">@csrf
                <x-ui.button type="submit" variant="primary" size="sm" icon="activity" data-diagnose-button :disabled="$dg?->isWaiting()">Diagnose this PC</x-ui.button>
            </form>
        @endif
    </div>
    <p class="text-xs text-slate-600">DMS looks at what it knows about this PC and asks the PC to check itself: disks, services, network and the Windows event log. It only reads. Nothing on the PC is changed.</p>

    @if ($dg === null)
        <p class="mt-3 text-sm text-slate-500" data-diagnosis-none>No diagnosis yet. Click Diagnose this PC.</p>
    @else
        @if ($dg->isWaiting())
            <x-ui.alert tone="info" class="mt-3" data-diagnosis-waiting>
                <p class="font-medium">Waiting for the PC to answer.</p>
                <p class="text-xs">This takes a few seconds when the PC is online. The page refreshes by itself. After 3 minutes the findings from the server are shown.</p>
            </x-ui.alert>
        @endif
        <p class="mt-3 text-xs text-slate-600" data-diagnosis-meta data-diagnosis-id="{{ $dg->id }}" data-diagnosis-status="{{ $dg->status }}">
            <span>{{ $dgStatusLabel[$dg->status] ?? $dg->status }}</span>, <span translate="no">{{ $dg->requested_at?->toDateTimeString() }}</span>
        </p>
        @if ($dg->note)
            <x-ui.alert tone="warning" class="mt-2" data-diagnosis-note><span>{{ $dg->note }}</span></x-ui.alert>
        @endif

        <ul class="mt-3 space-y-2" data-diagnosis-findings>
            @foreach ((array) $dg->findings as $f)
                @php $sev = $f['severity'] ?? 'info'; @endphp
                <li class="rounded-xl border border-slate-200 p-3 text-sm" data-finding="{{ $f['code'] }}" data-severity="{{ $sev }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-ui.badge :tone="$dgTone[$sev] ?? 'neutral'" :label="$dgLabel[$sev] ?? $sev" />
                        <span class="font-semibold text-slate-900">{{ $f['title'] }}</span>
                    </div>
                    <p class="mt-1 text-slate-700">{{ $f['detail'] }}</p>
                    <p class="mt-1"><strong>What to do:</strong> <span>{{ $f['fix'] }}</span></p>
                    @if (! empty($f['facts']))
                        <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-xs text-slate-600">
                            @foreach ($f['facts'] as $fact)
                                <dt>{{ $fact['label'] }}</dt><dd translate="no" class="break-words">{{ $fact['value'] }}</dd>
                            @endforeach
                        </dl>
                    @endif
                    @if (! empty($f['route']) && \Illuminate\Support\Facades\Route::has($f['route']))
                        <p class="mt-1 text-xs"><a class="underline" href="{{ route($f['route']) }}">{{ $dgRouteLabel[$f['route']] ?? 'Open the page' }}</a></p>
                    @endif
                </li>
            @endforeach
        </ul>

        @php $rep = $dg->report; @endphp
        @if (is_array($rep))
            <details class="mt-4 rounded-xl border border-slate-200 p-3 text-xs" data-diagnosis-raw>
                <summary class="cursor-pointer font-semibold">Details reported by the PC</summary>
                <div class="mt-2 space-y-3">
                    <section data-raw="os">
                        <h5 class="font-semibold">Windows and agent</h5>
                        <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5">
                            <dt>Windows</dt><dd translate="no">{{ $rep['os']['caption'] ?? '' }} {{ $rep['os']['build'] ?? '' }}</dd>
                            <dt>Last start</dt><dd translate="no">{{ $rep['os']['last_boot_at'] ?? '' }}</dd>
                            <dt>Agent version</dt><dd translate="no">{{ $rep['agent']['version'] ?? '' }}</dd>
                            <dt>Results waiting to be sent</dt><dd translate="no">{{ $rep['agent']['outbox_pending'] ?? '' }}</dd>
                            <dt>Network</dt><dd translate="no">{{ $rep['network']['server_host'] ?? '' }}: DNS {{ ($rep['network']['dns_ok'] ?? null) === null ? '-' : (($rep['network']['dns_ok']) ? 'ok '.($rep['network']['dns_ms'] ?? '').' ms' : 'failed') }}, TCP {{ ($rep['network']['tcp_ok'] ?? null) === null ? '-' : (($rep['network']['tcp_ok']) ? 'ok '.($rep['network']['tcp_ms'] ?? '').' ms' : 'failed') }}</dd>
                        </dl>
                    </section>
                    @if (! empty($rep['services']))
                        <section data-raw="services">
                            <h5 class="font-semibold">Services</h5>
                            <table class="mt-1 w-full text-left"><thead><tr><th>Name</th><th>Status</th><th>Start type</th></tr></thead><tbody>
                                @foreach ($rep['services'] as $s)
                                    <tr translate="no"><td>{{ $s['name'] }}@if (! empty($s['display_name'])) ({{ $s['display_name'] }})@endif</td><td>{{ $s['status'] }}</td><td>{{ $s['start_type'] }}</td></tr>
                                @endforeach
                            </tbody></table>
                        </section>
                    @endif
                    @if (! empty($rep['disks']))
                        <section data-raw="disks">
                            <h5 class="font-semibold">Disks</h5>
                            <table class="mt-1 w-full text-left"><thead><tr><th>Drive</th><th>Free</th><th>Total</th></tr></thead><tbody>
                                @foreach ($rep['disks'] as $d)
                                    <tr translate="no"><td>{{ $d['drive'] }}</td><td>{{ number_format(($d['free_bytes'] ?? 0) / 1073741824, 1) }} GB</td><td>{{ number_format(($d['total_bytes'] ?? 0) / 1073741824, 1) }} GB</td></tr>
                                @endforeach
                            </tbody></table>
                        </section>
                    @endif
                    @if (! empty($rep['events']))
                        <section data-raw="events">
                            <h5 class="font-semibold">Windows event log (errors, grouped)</h5>
                            <table class="mt-1 w-full text-left"><thead><tr><th>Log</th><th>Source</th><th>Event</th><th>Times</th><th>Message</th></tr></thead><tbody>
                                @foreach ($rep['events'] as $e)
                                    <tr translate="no"><td>{{ $e['log'] }}</td><td>{{ $e['source'] }}</td><td>{{ $e['event_id'] }}</td><td>{{ $e['count'] }}</td><td class="break-words">{{ $e['message'] }}</td></tr>
                                @endforeach
                            </tbody></table>
                        </section>
                    @endif
                    @if (! empty($rep['agent_log']))
                        <section data-raw="agent_log">
                            <h5 class="font-semibold">Agent log (warnings and errors)</h5>
                            <ul class="mt-1 space-y-0.5">
                                @foreach ($rep['agent_log'] as $l)
                                    <li translate="no" class="break-words">{{ $l['at'] }} {{ $l['level'] }} {{ $l['message'] }}</li>
                                @endforeach
                            </ul>
                        </section>
                    @endif
                    @if (! empty($rep['errors']))
                        <section data-raw="errors">
                            <h5 class="font-semibold">Parts the PC could not collect</h5>
                            <ul class="mt-1 space-y-0.5">@foreach ($rep['errors'] as $e)<li translate="no">{{ $e['section'] }}: {{ $e['message'] }}</li>@endforeach</ul>
                        </section>
                    @endif
                </div>
            </details>
        @endif

        @if ($dgList->count() > 1)
            <details class="mt-3 text-xs" data-diagnosis-history>
                <summary class="cursor-pointer font-semibold">Earlier diagnoses</summary>
                <ul class="mt-1 space-y-0.5">
                    @foreach ($dgList->slice(1) as $old)
                        <li><span translate="no">{{ $old->requested_at?->toDateTimeString() }}</span> <span>{{ $dgLabel[$old->worst ?? 'ok'] ?? '' }}</span></li>
                    @endforeach
                </ul>
            </details>
        @endif

        @if ($dg->isWaiting())
            <script>
                (function () {
                    var url = @json(route('admin.devices.diagnose.status', ['deviceId' => $device->id]));
                    var id = @json($dg->id);
                    var timer = setInterval(function () {
                        fetch(url, {headers: {'Accept': 'application/json'}, credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) {
                            if (!d.waiting || d.id !== id) { clearInterval(timer); window.location.hash = 'diagnose'; window.location.reload(); }
                        }).catch(function () {});
                    }, 3000);
                })();
            </script>
        @endif
    @endif
</div>
@endif
