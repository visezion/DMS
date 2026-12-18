<x-admin-layout title="Health check" heading="Health check">
    @php
        $statusTone = ['passed' => 'success', 'warning' => 'warning', 'failed' => 'danger', 'running' => 'info'];
        $statusLabel = ['passed' => 'Passed', 'warning' => 'Warning', 'failed' => 'Failed', 'running' => 'Running'];
        $checkTone = ['pass' => 'success', 'warn' => 'warning', 'fail' => 'danger', 'skip' => 'neutral'];
        $checkLabel = ['pass' => 'Pass', 'warn' => 'Warning', 'fail' => 'Failed', 'skip' => 'Skipped'];
        $triggerLabel = ['manual' => 'Manual', 'upgrade' => 'After an upgrade', 'daily' => 'Daily'];
        $user = auth()->user();
        $shown = fn ($run) => \App\Services\Health\HealthCheckVisibility::visibleResults((array) ($run->results ?? []), $user);
        $overall = fn ($run) => $run->status === 'running' ? 'running' : \App\Services\Health\HealthCheckRunner::overall($shown($run));
    @endphp

    {{-- Modern view only: the vital-signs monitor (partials/modern-desk/health-check); it hides the classic block below. --}}
    @include('partials.modern-desk.health-check')

    <div data-health-classic>
    <x-ui.page-header title="Health check" description="Self-test of the server and a test PC" icon="heart-pulse">
        <form method="POST" action="{{ route('admin.health-check.run') }}">@csrf
            <x-ui.button type="submit" variant="primary" icon="play" data-health-run>Run now</x-ui.button>
        </form>
    </x-ui.page-header>

    @if($errors->any())
        <x-ui.alert tone="danger" class="mb-4"><ul class="list-disc pl-4">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>
    @endif

    <div class="space-y-5" data-health-check-page>
        <x-ui.card title="Test PC" icon="monitor" description="The health check asks this PC to diagnose itself and reads the result. It changes nothing on the PC.">
            <form method="POST" action="{{ route('admin.health-check.settings') }}" class="flex flex-wrap items-end gap-3" data-health-settings>@csrf
                <label class="block text-sm">
                    <span class="block font-medium text-slate-700">Choose the test PC</span>
                    <select name="test_device_id" class="mt-1 block w-72 max-w-full rounded border-slate-300 text-sm">
                        <option value="">No test PC (server checks only)</option>
                        @foreach($devices as $d)
                            <option value="{{ $d->id }}" @selected($testDeviceId === (string) $d->id) translate="no">{{ $d->hostname }}</option>
                        @endforeach
                    </select>
                </label>
                <x-ui.button type="submit" variant="secondary">Save</x-ui.button>
            </form>
            @if($testDeviceId !== null && $testDevice === null)
                <p class="mt-2 text-sm text-amber-800" data-test-device-missing>The chosen test PC no longer exists. Choose another one.</p>
            @endif
            <p class="mt-3 text-xs text-slate-500"><span>Deployed version:</span> <span translate="no">{{ $deployed }}</span></p>
        </x-ui.card>

        <x-ui.card title="Last result" icon="activity" description="Every check of the most recent run">
            @if($last === null)
                <x-ui.empty icon="heart-pulse" title="No health check has run yet" text="Click Run now. DMS also runs it by itself after every upgrade and once a day." />
            @else
                @php $lastStatus = $overall($last); @endphp
                <div class="flex flex-wrap items-center gap-3" data-health-last data-last-status="{{ $lastStatus }}" data-last-id="{{ $last->id }}">
                    <x-ui.badge :tone="$statusTone[$lastStatus] ?? 'neutral'" :label="$statusLabel[$lastStatus] ?? $lastStatus" />
                    <span class="text-sm text-slate-600"><span>{{ $triggerLabel[$last->trigger] ?? $last->trigger }}</span>, <span translate="no">{{ $last->started_at?->toDateTimeString() }}</span></span>
                </div>
                @if($lastStatus === 'running')
                    <p class="mt-2 text-sm text-slate-600" data-health-waiting>Waiting for the test PC to answer. This page refreshes by itself.</p>
                @endif
                <ul class="mt-4 divide-y divide-slate-100" data-health-results>
                    @foreach($shown($last) as $r)
                        <li class="flex flex-wrap items-start gap-3 py-2" data-check="{{ $r['key'] }}" data-status="{{ $r['status'] }}">
                            <x-ui.badge :tone="! empty($r['pending']) ? 'info' : ($checkTone[$r['status']] ?? 'neutral')" :label="! empty($r['pending']) ? 'Waiting' : ($checkLabel[$r['status']] ?? $r['status'])" />
                            <div class="min-w-0 flex-1 text-sm">
                                <p class="font-medium text-slate-900">{{ $r['label'] }}</p>
                                <p class="text-slate-600">{{ $r['detail'] }}@if(! empty($r['value'])) <span class="text-slate-500" translate="no">{{ $r['value'] }}</span>@endif</p>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if($last->diagnosis_id && $testDevice)
                    <p class="mt-3 text-sm"><a class="underline" href="{{ route('admin.devices.show', ['deviceId' => $testDevice->id]) }}#diagnose">Open the test PC and read its diagnosis</a></p>
                @endif
            @endif
        </x-ui.card>

        <x-ui.card title="History" icon="history" description="The last 20 runs" flush>
            @if($runs->isEmpty())
                <x-ui.empty icon="history" title="No runs yet" text="Runs appear here after the first health check." />
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm" data-health-history>
                        <thead><tr class="text-left text-slate-500"><th class="px-4 py-2">Started</th><th class="px-4 py-2">Started by</th><th class="px-4 py-2">Result</th><th class="px-4 py-2">Checks</th></tr></thead>
                        <tbody>
                            @foreach($runs as $run)
                                @php $st = $overall($run); $rows = $shown($run); $bad = count(array_filter($rows, fn ($r) => $r['status'] === 'fail')); $warn = count(array_filter($rows, fn ($r) => $r['status'] === 'warn')); @endphp
                                <tr class="border-t border-slate-100" data-run="{{ $run->id }}" data-run-status="{{ $st }}">
                                    <td class="px-4 py-2" translate="no">{{ $run->started_at?->toDateTimeString() }}</td>
                                    <td class="px-4 py-2">{{ $triggerLabel[$run->trigger] ?? $run->trigger }}</td>
                                    <td class="px-4 py-2"><x-ui.badge :tone="$statusTone[$st] ?? 'neutral'" :label="$statusLabel[$st] ?? $st" /></td>
                                    <td class="px-4 py-2 text-slate-600"><span translate="no">{{ count($rows) }}</span> <span>checks</span>@if($bad > 0), <span translate="no">{{ $bad }}</span> <span>failed</span>@endif @if($warn > 0), <span translate="no">{{ $warn }}</span> <span>with a warning</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.card>
    </div>
    </div>

    @if($last !== null && $overall($last) === 'running')
        <script>
            (function () {
                var url = @json(route('admin.health-check.status'));
                var lastId = @json($last->id);
                var timer = setInterval(function () {
                    fetch(url, {headers: {'Accept': 'application/json'}, credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) {
                        if (!d.running || d.id !== lastId) { clearInterval(timer); window.location.reload(); }
                    }).catch(function () {});
                }, 5000);
            })();
        </script>
    @endif
</x-admin-layout>
