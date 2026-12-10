<x-admin-layout title="Integrations" heading="Integrations">
    @php
        $badge = [
            'enabled' => 'bg-green-100 text-green-800',
            'degraded' => 'bg-amber-100 text-amber-800',
            'disabled' => 'bg-slate-200 text-slate-700',
            'unconfigured' => 'bg-slate-100 text-slate-600',
        ];
        $outboxBadge = ['delivered' => 'bg-green-100 text-green-800', 'pending' => 'bg-amber-100 text-amber-800', 'dead' => 'bg-red-100 text-red-800'];
        $btn = 'rounded px-3 py-1 text-xs';
    @endphp

    <x-ui.page-header title="Integrations" description="Connect email, SSO and other services" help="Connect DMS to your own mail server, SIEM or automation. Every integration is optional: DMS keeps working when one is down, and messages are queued and retried." icon="plug">
        <x-ui.button variant="secondary" icon="building-2" :href="route('admin.settings.organization')">Organization settings</x-ui.button>
    </x-ui.page-header>

    @if($deadCount > 0)
        <x-ui.alert tone="danger">{{ $deadCount }} delivery(ies) gave up after repeated failures. Review the delivery log below and retry after fixing the connection.</x-ui.alert>
    @endif
    @php $flash = session('integration_flash'); $testFlash = session('integration_test'); @endphp
    @if(is_array($flash))
        <x-ui.alert tone="success">@if(($flash['pre'] ?? '') !== '')<span>{{ $flash['pre'] }}</span> @endif<span translate="no">"{{ $flash['name'] }}"</span> <span>{{ $flash['post'] }}</span></x-ui.alert>
    @endif
    @if(is_array($testFlash) && ($testFlash['ok'] ?? false))
        <x-ui.alert tone="success"><span>Test succeeded for</span> <span translate="no">"{{ $testFlash['name'] }}"</span>: <span>{{ $testFlash['plain'] }}</span>@if(! empty($testFlash['detail'])) <code translate="no" class="break-all text-xs">{{ $testFlash['detail'] }}</code>@endif</x-ui.alert>
    @elseif(is_array($testFlash) && $errors->has('test'))
        <x-ui.alert tone="danger">
            <span>Test failed for</span> <span translate="no">"{{ $testFlash['name'] }}"</span>: <span data-integration-error>{{ $errors->first('test') }}</span>
            @if(! empty($testFlash['detail']))
                <details class="mt-1 text-xs"><summary class="cursor-pointer">Technical detail</summary><code translate="no" class="break-all">{{ $testFlash['detail'] }}</code></details>
            @endif
        </x-ui.alert>
    @elseif($errors->has('test') || $errors->has('delete') || $errors->has('enable') || $errors->has('enabled'))
        <x-ui.alert tone="danger"><span data-integration-error>{{ $errors->first('test') ?: ($errors->first('delete') ?: ($errors->first('enable') ?: $errors->first('enabled'))) }}</span></x-ui.alert>
    @endif

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4">
        <h3 class="font-semibold mb-3">Configured integrations</h3>
        @forelse($instances as $instance)
            @php $m = $manifests[$instance->connector] ?? null; @endphp
            <div class="border border-slate-200 rounded-xl p-3 mb-3" data-instance="{{ $instance->id }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        @php
$typeName = (string) ($m?->name ?? $instance->connector);
$typeNameLocal = app(\App\Support\UiTextLocalizer::class)->translatePlain($typeName, app()->getLocale())['text'];
$sameAsType = in_array(trim($instance->name), [trim($typeName), trim($typeNameLocal)], true);
@endphp
                        <div class="font-medium">@if($sameAsType)<span>{{ $instance->name }}</span>@else<span translate="no">{{ $instance->name }}</span>@endif @if(!$sameAsType) <span class="text-xs text-slate-500">&middot; <span>{{ $typeName }}</span></span>@endif</div>
                        <div class="mt-1 flex items-center gap-2 text-xs">
                            <span class="rounded-full px-2 py-0.5 {{ $badge[$instance->state] ?? 'bg-slate-100 text-slate-600' }}" data-state-badge>{{ \App\Models\ConnectorInstance::stateLabel($instance->state) }}</span>
                            @if($instance->last_checked_at)<span class="text-slate-500"><span>checked</span> <span translate="no">{{ $instance->last_checked_at->diffForHumans() }}</span></span>@endif
                            @if($instance->circuitOpen())<span class="text-amber-700"><span>paused until</span> <span translate="no">{{ $instance->circuit_open_until->format('H:i') }}</span> <span>(repeated failures)</span></span>@endif
                        </div>
                        @if($instance->last_error)@php $lastError = \App\Support\IntegrationErrorText::explain((string) $instance->last_error); @endphp
                        <div class="mt-1 text-xs text-red-700"><span>Last error:</span> <span>{{ $lastError['plain'] }}</span>@if($lastError['detail']) <details class="inline"><summary class="inline cursor-pointer text-slate-500">Technical detail</summary> <code translate="no" class="break-all">{{ $lastError['detail'] }}</code></details>@endif</div>@endif
                        @if(($m?->can('llm_provider')) && ! empty($instance->config['model']))
                            @php $lic = \App\Ai\ModelLicenceAdvisor::classify((string) $instance->config['model']); $licTone = ['green' => 'bg-green-100 text-green-800', 'amber' => 'bg-amber-100 text-amber-800', 'red' => 'bg-red-100 text-red-800', 'unknown' => 'bg-slate-100 text-slate-700'][$lic['level']]; @endphp
                            <div class="mt-1 text-xs" data-model-licence><span class="rounded-full px-2 py-0.5 {{ $licTone }}">{{ $lic['level'] }}</span> {{ $lic['family'] }} ({{ $lic['licence'] }}): {{ $lic['note'] }} <span class="text-slate-500">Guidance, not legal advice; DMS ships no model weights.</span></div>
                        @endif
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <form method="POST" action="{{ route('admin.integrations.test', $instance->id) }}">@csrf<button class="{{ $btn }} bg-slate-100 text-slate-800">Test</button></form>
                        @if($instance->enabled)
                            <form method="POST" action="{{ route('admin.integrations.disable', $instance->id) }}">@csrf<button class="{{ $btn }} bg-slate-100 text-slate-800">Disable</button></form>
                        @else
                            <form method="POST" action="{{ route('admin.integrations.enable', $instance->id) }}">@csrf<button class="{{ $btn }} bg-skyline text-white">Enable</button></form>
                        @endif
                        <a href="{{ route('admin.integrations.edit', $instance->id) }}" class="{{ $btn }} bg-slate-100 text-slate-800">Configure</a>
                        @unless($instance->enabled)
                            <form method="POST" action="{{ route('admin.integrations.delete', $instance->id) }}" onsubmit="return confirm('Delete this integration?')">@csrf<button class="{{ $btn }} bg-red-50 text-red-700">Delete</button></form>
                        @endunless
                    </div>
                </div>
            </div>
        @empty
            <p class="text-sm text-slate-600">Nothing configured yet. Add one from the list below.</p>
        @endforelse
    </div>

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4">
        <h3 class="font-semibold mb-3">Available connectors</h3>
        <div class="grid gap-3 md:grid-cols-3">
            @foreach($manifests as $manifest)
                @continue($manifest->id === 'papercut' && $instances->contains(fn ($i) => $i->connector === 'papercut'))
                <div class="border border-slate-200 rounded-xl p-3 flex flex-col">
                    <div class="font-medium">{{ $manifest->name }}</div>
                    <p class="text-xs text-slate-600 mt-1 flex-1">{{ $manifest->description }}</p>
                    <a href="{{ route('admin.integrations.create', $manifest->id) }}" class="mt-3 {{ $btn }} bg-skyline text-white text-center">Add</a>
                </div>
            @endforeach
        </div>
    </div>

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4" id="notification-routing">
        <h3 class="font-semibold">Notification routing</h3>
        <p class="text-xs text-slate-600 mt-1 mb-3">Choose which events are sent to which integration. Only enabled integrations receive them.</p>
        @php
            // Only integrations that can deliver a notice (e-mail, SIEM, webhook); LDAP and SSO were offered too.
            $routable = $instances->filter(fn ($i) => isset($manifests[$i->connector]) && collect(['notifier', 'siem_sink', 'webhook_sink'])->contains(fn ($c) => $manifests[$i->connector]->can($c)));
        @endphp
        @if($routable->isEmpty())
            <p class="text-sm text-slate-600">Add an e-mail, syslog or webhook integration first.</p>
        @else
            <form method="POST" action="{{ route('admin.integrations.routing') }}">
                @csrf
                @foreach($events as $type => $event)
                    <fieldset class="border-t border-slate-100 py-3">
                        <legend class="text-sm font-medium">{{ $event['label'] }}</legend>
                        <p class="text-xs text-slate-500 mb-2">{{ $event['description'] }}</p>
                        <div class="flex flex-wrap gap-4">
                            @foreach($routable as $instance)
                                <label class="flex items-center gap-2 text-sm">
                                    <input type="checkbox" name="routes[{{ $type }}][]" value="{{ $instance->id }}" @checked(in_array($instance->id, $routes[$type] ?? [], true)) />
                                    {{ $instance->name }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endforeach
                <button class="mt-2 rounded bg-skyline text-white px-4 py-2 text-sm">Save routing</button>
            </form>
        @endif
    </div>

    <div class="rounded-2xl bg-white border border-slate-200 p-4" id="delivery-log">
        <h3 class="font-semibold mb-3">Delivery log (last 50)</h3>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-1 pr-3">Time</th><th class="pr-3">Event</th><th class="pr-3">To</th><th class="pr-3">Status</th><th class="pr-3">Tries</th><th>Detail</th></tr></thead>
                <tbody>
                @forelse($log as $row)
                    <tr class="border-t border-slate-100 align-top">
                        <td class="py-1 pr-3 whitespace-nowrap">{{ $row->created_at?->format('Y-m-d H:i') }}</td>
                        <td class="pr-3">{{ $events[$row->event_type]['label'] ?? \App\Support\EnumLabel::words(str_replace('.', '_', (string) $row->event_type)) }}</td>
                        <td class="pr-3">{{ $instanceNames[$row->connector_instance_id] ?? 'removed' }}</td>
                        <td class="pr-3"><span class="rounded-full px-2 py-0.5 text-xs {{ $outboxBadge[$row->status] ?? '' }}">{{ ['delivered' => 'Delivered', 'pending' => 'Waiting', 'dead' => 'Gave up'][$row->status] ?? $row->status }}</span></td>
                        <td class="pr-3">{{ $row->attempts }}</td>
                        <td class="text-xs text-slate-600">
                            @php $rowError = \App\Support\IntegrationErrorText::explain((string) $row->last_error); @endphp
                            <span>{{ $rowError['plain'] }}</span>@if($rowError['detail']) <details class="inline"><summary class="inline cursor-pointer text-slate-500">Technical detail</summary> <code translate="no" class="break-all">{{ $rowError['detail'] }}</code></details>@endif
                            @if($row->status !== 'delivered' && $row->status === 'dead')
                                <form method="POST" action="{{ route('admin.integrations.retry', $row->id) }}" class="inline">@csrf<button class="underline text-skyline">Retry</button></form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="py-2 text-slate-500">No deliveries yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-admin-layout>
