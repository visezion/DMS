<x-admin-layout title="Integrations" heading="Integrations">
    @php
        $stateTone = ['enabled' => 'success', 'degraded' => 'warning', 'disabled' => 'neutral', 'unconfigured' => 'neutral'];
        $stateIcon = ['enabled' => 'circle-check', 'degraded' => 'triangle-alert', 'disabled' => 'pause', 'unconfigured' => 'circle-dashed'];
        $outboxTone = ['delivered' => 'success', 'pending' => 'warning', 'dead' => 'danger'];
        $enabledCount = $instances->where('state', 'enabled')->count();
        $attentionCount = $instances->where('state', 'degraded')->count() + (int) $deadCount;
    @endphp

    <div data-integ-classic>
    <x-ui.page-header title="Integrations" description="Connect email, SSO and other services" help="Connect DMS to your own mail server, SIEM or automation. Every integration is optional: DMS keeps working when one is down, and messages are queued and retried." icon="plug">
        <x-ui.button variant="secondary" icon="building-2" :href="route('admin.settings.organization')">Organization settings</x-ui.button>
    </x-ui.page-header>
    </div>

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

    {{-- Modern view only: the patch bay (partials/modern-desk/integrations); it hides the classic blocks marked data-integ-classic. --}}
    @include('partials.modern-desk.integrations')

    <div data-integ-classic>
    <section class="ds-stats">
        <x-ui.stat label="Configured integrations" :value="$instances->count()" icon="plug" />
        <x-ui.stat label="Enabled" :value="$enabledCount" icon="circle-check" :tone="$enabledCount > 0 ? 'success' : null" />
        <x-ui.stat label="Needs attention" :value="$attentionCount" icon="triangle-alert" :tone="$attentionCount > 0 ? 'warning' : null" hint="Partly working, or deliveries that gave up." />
    </section>

    <x-ui.card title="Configured integrations" icon="plug">
        <x-slot:actions><x-ui.button variant="primary" icon="plus" href="#available-connectors">Add</x-ui.button></x-slot:actions>
        <div class="space-y-3">
        @forelse($instances as $instance)
            @php $m = $manifests[$instance->connector] ?? null; @endphp
            <div class="border border-slate-200 rounded-xl p-3" data-instance="{{ $instance->id }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        @php
$typeName = (string) ($m?->name ?? $instance->connector);
$typeNameLocal = app(\App\Support\UiTextLocalizer::class)->translatePlain($typeName, app()->getLocale())['text'];
$sameAsType = in_array(trim($instance->name), [trim($typeName), trim($typeNameLocal)], true);
@endphp
                        <div class="font-medium">@if($sameAsType)<span>{{ $instance->name }}</span>@else<span translate="no">{{ $instance->name }}</span>@endif @if(!$sameAsType) <span class="text-xs text-slate-500">&middot; <span>{{ $typeName }}</span></span>@endif</div>
                        <div class="mt-1 flex flex-wrap items-center gap-2 text-xs">
                            <x-ui.badge :tone="$stateTone[$instance->state] ?? 'neutral'" :icon="$stateIcon[$instance->state] ?? 'circle-dashed'" :label="\App\Models\ConnectorInstance::stateLabel($instance->state)" data-state-badge />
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
                        <form method="POST" action="{{ route('admin.integrations.test', $instance->id) }}">@csrf<x-ui.button variant="secondary" size="sm" type="submit" icon="play">Test</x-ui.button></form>
                        @if($instance->enabled)
                            <form method="POST" action="{{ route('admin.integrations.disable', $instance->id) }}">@csrf<x-ui.button variant="secondary" size="sm" type="submit" icon="pause">Disable</x-ui.button></form>
                        @else
                            <form method="POST" action="{{ route('admin.integrations.enable', $instance->id) }}">@csrf<x-ui.button variant="primary" size="sm" type="submit" icon="power">Enable</x-ui.button></form>
                        @endif
                        <x-ui.button variant="secondary" size="sm" icon="sliders-horizontal" :href="route('admin.integrations.edit', $instance->id)">Configure</x-ui.button>
                        @unless($instance->enabled)
                            <form method="POST" action="{{ route('admin.integrations.delete', $instance->id) }}" onsubmit="return confirm('Delete this integration?')">@csrf<x-ui.button variant="danger" size="sm" type="submit" icon="trash-2">Delete</x-ui.button></form>
                        @endunless
                    </div>
                </div>
            </div>
        @empty
            <x-ui.empty icon="plug" title="Nothing configured yet. Add one from the list below." text="Every integration is optional; DMS keeps working without them.">
                <x-ui.button variant="primary" icon="plus" href="#available-connectors">Add</x-ui.button>
            </x-ui.empty>
        @endforelse
        </div>
    </x-ui.card>

    <x-ui.card id="available-connectors" class="mt-4" title="Available connectors" icon="layers">
        <div class="grid gap-3 md:grid-cols-3">
            @foreach($manifests as $manifest)
                @continue($manifest->id === 'papercut' && $instances->contains(fn ($i) => $i->connector === 'papercut'))
                <div class="border border-slate-200 rounded-xl p-3 flex flex-col">
                    <div class="font-medium">{{ $manifest->name }}</div>
                    <p class="text-xs text-slate-600 mt-1 flex-1">{{ $manifest->description }}</p>
                    <x-ui.button variant="secondary" size="sm" icon="plus" class="mt-3 justify-center" :href="route('admin.integrations.create', $manifest->id)">Add</x-ui.button>
                </div>
            @endforeach
        </div>
    </x-ui.card>

    <x-ui.card id="notification-routing" class="mt-4" title="Notification routing" icon="bell" description="Choose which events are sent to which integration. Only enabled integrations receive them.">
        @php
            // Only integrations that can deliver a notice (e-mail, SIEM, webhook); LDAP and SSO were offered too.
            $routable = $instances->filter(fn ($i) => isset($manifests[$i->connector]) && collect(['notifier', 'siem_sink', 'webhook_sink'])->contains(fn ($c) => $manifests[$i->connector]->can($c)));
        @endphp
        @if($routable->isEmpty())
            <x-ui.empty icon="bell" title="Add an e-mail, syslog or webhook integration first." />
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
                <x-ui.button class="mt-2" variant="primary" type="submit" icon="save">Save routing</x-ui.button>
            </form>
        @endif
    </x-ui.card>

    <x-ui.card id="delivery-log" class="mt-4" title="Delivery log (last 50)" icon="scroll-text" flush>
        <div class="ds-table-wrap">
            <table class="ds-table">
                <thead><tr><th>Time</th><th>Event</th><th>To</th><th>Status</th><th>Tries</th><th>Detail</th></tr></thead>
                <tbody>
                @forelse($log as $row)
                    <tr class="align-top">
                        <td class="whitespace-nowrap">{{ $row->created_at?->format('Y-m-d H:i') }}</td>
                        <td>{{ $events[$row->event_type]['label'] ?? \App\Support\EnumLabel::words(str_replace('.', '_', (string) $row->event_type)) }}</td>
                        <td>{{ $instanceNames[$row->connector_instance_id] ?? 'removed' }}</td>
                        <td><x-ui.badge :tone="$outboxTone[$row->status] ?? 'neutral'" :label="['delivered' => 'Delivered', 'pending' => 'Waiting', 'dead' => 'Gave up'][$row->status] ?? $row->status" /></td>
                        <td>{{ $row->attempts }}</td>
                        <td class="text-xs text-slate-600">
                            @php $rowError = \App\Support\IntegrationErrorText::explain((string) $row->last_error); @endphp
                            <span>{{ $rowError['plain'] }}</span>@if($rowError['detail']) <details class="inline"><summary class="inline cursor-pointer text-slate-500">Technical detail</summary> <code translate="no" class="break-all">{{ $rowError['detail'] }}</code></details>@endif
                            @if($row->status !== 'delivered' && $row->status === 'dead')
                                <form method="POST" action="{{ route('admin.integrations.retry', $row->id) }}" class="inline">@csrf<x-ui.button variant="secondary" size="sm" type="submit" icon="rotate-ccw">Retry</x-ui.button></form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><x-ui.empty icon="inbox" title="No deliveries yet." text="Messages sent to your integrations will be listed here." /></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </x-ui.card>
    </div>
</x-admin-layout>
