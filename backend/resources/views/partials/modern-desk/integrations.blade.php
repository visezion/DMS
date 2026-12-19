{{--
    Modern view, Settings > Integrations: "The Patch Bay". Every integration is a hardware module in a rack: a status LED, the logo tile, a cable that
    pulses towards the DMS hub while the module is connected, and a drawer that slides out with its actions. Free connectors are empty slots with an
    unplugged cable; notification routing is a crosspoint matrix; the delivery log is the signal log. Included by admin/integrations/index.blade.php,
    so it reads that view's $instances, $manifests, $events, $routes, $log, $instanceNames, $deadCount. No extra queries and no secrets: it shows exactly
    what the classic page shows and posts the same forms to the same routes. Shown only in the modern view (.mu-only); the classic blocks are hidden
    there (data-integ-classic).
--}}
@php
    $ibTone = ['enabled' => 'live', 'degraded' => 'warn', 'disabled' => 'off', 'unconfigured' => 'off'];
    $ibIcons = ['notification' => 'bell', 'backup' => 'hard-drive', 'identity' => 'key-round', 'network' => 'network', 'printing' => 'printer', 'remote' => 'monitor', 'ai' => 'bot', 'automation' => 'zap', 'siem' => 'activity'];
    $ibLive = $instances->where('state', 'enabled')->count();
    $ibWarn = $instances->filter(fn ($i) => $i->state === 'degraded' || ($i->last_error ?? '') !== '')->count() + (int) $deadCount;
    $ibText = app(\App\Support\UiTextLocalizer::class);
    $ibRoutable = $instances->filter(fn ($i) => isset($manifests[$i->connector]) && collect(['notifier', 'siem_sink', 'webhook_sink'])->contains(fn ($c) => $manifests[$i->connector]->can($c)));
    $ibOutbox = ['delivered' => ['live', 'Delivered'], 'pending' => ['warn', 'Waiting'], 'dead' => ['bad', 'Gave up']];
    $ibFree = $manifests;
@endphp

<section class="mu-only mu-desk-integrations" data-mu-desk="integrations" aria-label="Integrations">
    <header class="ib-head">
        <div class="ib-head__title">
            <h2>Integrations</h2>
            <p>Plug in your mail server, SIEM, sign-in and more. A lit cable means the module is connected to DMS.</p>
        </div>
        <a class="ib-cta" href="{{ route('admin.settings.organization') }}"><x-icon name="building-2" :size="16" /> <span>Organization settings</span></a>
    </header>

    <div class="ib-hub" data-ib-hub data-health="{{ $ibWarn > 0 ? 'warn' : ($ibLive > 0 ? 'live' : 'off') }}">
        <svg class="ib-hub__core" viewBox="0 0 120 120" aria-hidden="true" focusable="false">
            <circle class="ib-hub__ring ib-hub__ring--a" cx="60" cy="60" r="50" />
            <circle class="ib-hub__ring ib-hub__ring--b" cx="60" cy="60" r="38" />
            <circle class="ib-hub__disc" cx="60" cy="60" r="26" />
            <text x="60" y="66" text-anchor="middle" class="ib-hub__txt" translate="no">DMS</text>
        </svg>
        <div class="ib-hub__body">
            <strong>DMS hub</strong>
            <span>Every connected module reports here. DMS keeps working when one is down, and messages are queued and retried.</span>
        </div>
        <svg class="ib-hub__wave" viewBox="0 0 240 40" preserveAspectRatio="none" aria-hidden="true" focusable="false"><path d="M0 20 C 20 2, 40 2, 60 20 S 100 38, 120 20 S 160 2, 180 20 S 220 38, 240 20" /></svg>
        <ul class="ib-hub__stats">
            <li><strong translate="no">{{ $instances->count() }}</strong> <span>Configured integrations</span></li>
            <li data-tone="live"><strong translate="no">{{ $ibLive }}</strong> <span>Enabled</span></li>
            <li data-tone="{{ $ibWarn > 0 ? 'warn' : 'off' }}"><strong translate="no">{{ $ibWarn }}</strong> <span>Needs attention</span></li>
            <li data-tone="off" data-ib-available><strong translate="no">{{ count($ibFree) }}</strong> <span>Connector types to add</span></li>
        </ul>
    </div>

    <div class="ib-rack" data-ib-rack>
        <span class="ib-rack__spine" aria-hidden="true" data-live="{{ $ibLive > 0 ? 1 : 0 }}"></span>
        @forelse ($instances as $instance)
            @php
                $m = $manifests[$instance->connector] ?? null;
                $typeName = (string) ($m?->name ?? $instance->connector);
                $typeNameLocal = $ibText->translatePlain($typeName, app()->getLocale())['text'];
                $sameAsType = in_array(trim($instance->name), [trim($typeName), trim($typeNameLocal)], true);
                $tone = $ibTone[$instance->state] ?? 'off';
                $icon = $ibIcons[$m?->category ?? ''] ?? 'plug';
                $lastError = $instance->last_error ? \App\Support\IntegrationErrorText::explain((string) $instance->last_error) : null;
            @endphp
            <article class="ib-unit" data-ib-unit="{{ $instance->id }}" data-tone="{{ $tone }}" data-state="{{ $instance->state }}" style="--i: {{ $loop->index }}">
                <span class="ib-unit__cable" aria-hidden="true"><i></i></span>
                <details class="ib-drawer" @if ($tone === 'warn' || $lastError) open @endif>
                    <summary class="ib-face">
                        <span class="ib-led" aria-hidden="true"></span>
                        <span class="ib-logo" aria-hidden="true"><x-icon :name="$icon" :size="26" /></span>
                        <span class="ib-face__name">
                            <strong>@if ($sameAsType)<span>{{ $instance->name }}</span>@else<span translate="no">{{ $instance->name }}</span>@endif</strong>
                            <small>@if (! $sameAsType)<span>{{ $typeName }}</span> &middot; @endif<span data-state-badge>{{ \App\Models\ConnectorInstance::stateLabel($instance->state) }}</span>
                                @if ($instance->last_checked_at) &middot; <span>checked</span> <span translate="no">{{ $instance->last_checked_at->diffForHumans() }}</span>@endif</small>
                        </span>
                        <span class="ib-vu" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>
                        <span class="ib-face__open"><span>Settings</span> <x-icon name="chevron-down" :size="16" /></span>
                    </summary>
                    <div class="ib-drawer__body">
                        @if ($instance->circuitOpen())
                            <div class="ib-note ib-note--warn"><span>paused until</span> <span translate="no">{{ $instance->circuit_open_until->format('H:i') }}</span> <span>(repeated failures)</span></div>
                        @endif
                        @if ($lastError)
                            <div class="ib-note ib-note--bad"><span>Last error:</span> <span>{{ $lastError['plain'] }}</span>
                                @if ($lastError['detail'])<details class="ib-tech"><summary>Technical detail</summary> <code translate="no">{{ $lastError['detail'] }}</code></details>@endif</div>
                        @endif
                        @if ($m?->can('llm_provider') && ! empty($instance->config['model']))
                            @php $lic = \App\Ai\ModelLicenceAdvisor::classify((string) $instance->config['model']); @endphp
                            <div class="ib-note" data-model-licence><span class="ib-pill" data-level="{{ $lic['level'] }}">{{ $lic['level'] }}</span> {{ $lic['family'] }} ({{ $lic['licence'] }}): {{ $lic['note'] }} <em>Guidance, not legal advice; DMS ships no model weights.</em></div>
                        @endif
                        <div class="ib-actions">
                            <form method="POST" action="{{ route('admin.integrations.test', $instance->id) }}">@csrf<button type="submit" class="ib-btn"><x-icon name="play" :size="15" /> <span>Test</span></button></form>
                            @if ($instance->enabled)
                                <form method="POST" action="{{ route('admin.integrations.disable', $instance->id) }}">@csrf<button type="submit" class="ib-btn"><x-icon name="pause" :size="15" /> <span>Disable</span></button></form>
                            @else
                                <form method="POST" action="{{ route('admin.integrations.enable', $instance->id) }}">@csrf<button type="submit" class="ib-btn ib-btn--primary"><x-icon name="power" :size="15" /> <span>Enable</span></button></form>
                            @endif
                            <a class="ib-btn" href="{{ route('admin.integrations.edit', $instance->id) }}"><x-icon name="sliders-horizontal" :size="15" /> <span>Configure</span></a>
                            @unless ($instance->enabled)
                                <form method="POST" action="{{ route('admin.integrations.delete', $instance->id) }}" data-confirm-message="{{ $ibText->translatePlain('Delete this integration?', app()->getLocale())['text'] }}" onsubmit="return confirm(this.dataset.confirmMessage)">@csrf<button type="submit" class="ib-btn ib-btn--danger"><x-icon name="trash-2" :size="15" /> <span>Delete</span></button></form>
                            @endunless
                        </div>
                    </div>
                </details>
            </article>
        @empty
            <div class="ib-empty">
                <x-icon name="plug" :size="34" />
                <div><strong>Nothing configured yet. Add one from the list below.</strong><span>Every integration is optional; DMS keeps working without them.</span></div>
            </div>
        @endforelse
    </div>

    <section class="ib-block" data-ib-slots>
        <h3><x-icon name="layers" :size="18" /> <span>Available connectors</span></h3>
        <div class="ib-slots">
            @foreach ($ibFree as $manifest)
                @continue($manifest->id === 'papercut' && $instances->contains(fn ($i) => $i->connector === 'papercut'))
                <a class="ib-slot" href="{{ route('admin.integrations.create', $manifest->id) }}" style="--i: {{ $loop->index }}">
                    <span class="ib-slot__jack" aria-hidden="true"><x-icon :name="$ibIcons[$manifest->category] ?? 'plug'" :size="22" /></span>
                    <span class="ib-slot__text"><strong>{{ $manifest->name }}</strong><small>{{ $manifest->description }}</small></span>
                    <span class="ib-slot__add"><x-icon name="plus" :size="15" /> <span>Add</span></span>
                </a>
            @endforeach
        </div>
    </section>

    <section class="ib-block" data-ib-routing>
        <h3><x-icon name="bell" :size="18" /> <span>Notification routing</span></h3>
        <p class="ib-block__hint">Choose which events are sent to which integration. Only enabled integrations receive them.</p>
        @if ($ibRoutable->isEmpty())
            <div class="ib-empty ib-empty--slim"><x-icon name="bell" :size="26" /><div><strong>Add an e-mail, syslog or webhook integration first.</strong></div></div>
        @else
            <form method="POST" action="{{ route('admin.integrations.routing') }}" class="ib-matrix-form">
                @csrf
                <div class="ib-matrix" role="group" aria-label="Notification routing" style="--cols: {{ $ibRoutable->count() }}">
                    <div class="ib-matrix__row ib-matrix__row--head">
                        <span></span>
                        @foreach ($ibRoutable as $instance)
                            <span class="ib-matrix__col" translate="no">{{ $instance->name }}</span>
                        @endforeach
                    </div>
                    @foreach ($events as $type => $event)
                        <div class="ib-matrix__row">
                            <span class="ib-matrix__event"><strong>{{ $event['label'] }}</strong><small>{{ $event['description'] }}</small></span>
                            @foreach ($ibRoutable as $instance)
                                <label class="ib-jack">
                                    <input type="checkbox" name="routes[{{ $type }}][]" value="{{ $instance->id }}" @checked(in_array($instance->id, $routes[$type] ?? [], true)) />
                                    <span class="ib-jack__dot" aria-hidden="true"></span>
                                    <span class="sr-only" translate="no">{{ $instance->name }}</span>
                                </label>
                            @endforeach
                        </div>
                    @endforeach
                </div>
                <button type="submit" class="ib-btn ib-btn--primary ib-matrix__save"><x-icon name="save" :size="15" /> <span>Save routing</span></button>
            </form>
        @endif
    </section>

    <section class="ib-block" data-ib-log>
        <h3><x-icon name="scroll-text" :size="18" /> <span>Delivery log (last 50)</span></h3>
        @if ($log->isEmpty())
            <div class="ib-empty ib-empty--slim"><x-icon name="inbox" :size="26" /><div><strong>No deliveries yet.</strong><span>Messages sent to your integrations will be listed here.</span></div></div>
        @else
            <ol class="ib-log">
                @foreach ($log as $row)
                    @php
                        $rowError = \App\Support\IntegrationErrorText::explain((string) $row->last_error);
                        [$rowTone, $rowLabel] = $ibOutbox[$row->status] ?? ['off', $row->status];
                    @endphp
                    <li class="ib-log__row" data-tone="{{ $rowTone }}">
                        <span class="ib-led ib-led--sm" aria-hidden="true"></span>
                        <time class="ib-log__time" translate="no">{{ $row->created_at?->format('Y-m-d H:i') }}</time>
                        <span class="ib-log__event">{{ $events[$row->event_type]['label'] ?? \App\Support\EnumLabel::words(str_replace('.', '_', (string) $row->event_type)) }}</span>
                        <span class="ib-log__to"><x-icon name="arrow-right" :size="13" /> <span @if (! isset($instanceNames[$row->connector_instance_id])) @else translate="no" @endif>{{ $instanceNames[$row->connector_instance_id] ?? 'removed' }}</span></span>
                        <span class="ib-log__status"><span>{{ $rowLabel }}</span> <small translate="no">&times;{{ $row->attempts }}</small></span>
                        <span class="ib-log__detail">
                            <span>{{ $rowError['plain'] }}</span>
                            @if ($rowError['detail'])<details class="ib-tech"><summary>Technical detail</summary> <code translate="no">{{ $rowError['detail'] }}</code></details>@endif
                            @if ($row->status === 'dead')
                                <form method="POST" action="{{ route('admin.integrations.retry', $row->id) }}" class="ib-log__retry">@csrf<button type="submit" class="ib-btn ib-btn--sm"><x-icon name="rotate-ccw" :size="14" /> <span>Retry</span></button></form>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>
</section>

<style>
    {{-- The patch bay replaces the classic header, number cards and four cards; the alerts above stay. --}}
    html[data-ui="modern"] [data-integ-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-integrations { display: grid !important; gap: 22px; margin-bottom: 16px; color: #f4f4f5; container-type: inline-size; container-name: ibay; }
    html[data-ui="modern"] .mu-desk-integrations :is(h2, h3) { margin: 0; color: #fff; letter-spacing: -.02em; text-shadow: 0 1px 12px rgba(0, 0, 0, .45); }
    html[data-ui="modern"] .mu-desk-integrations a:is(:link, :visited) { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .mu-desk-integrations small, html[data-ui="modern"] .mu-desk-integrations p { text-shadow: 0 1px 8px rgba(0, 0, 0, .5); }

    {{-- Head --}}
    html[data-ui="modern"] .ib-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 14px 20px; padding: 18px 22px; border-radius: 24px; border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .3); background: linear-gradient(160deg, rgba(8, 8, 12, calc(.30 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.40 + var(--mu-frost, 0) * .30))); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); animation: ib-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .ib-head__title h2 { font-size: clamp(2rem, 3.2vw, 2.9rem); font-weight: 700; line-height: 1.05; }
    html[data-ui="modern"] .ib-head__title p { margin: 8px 0 0; font-size: 14.5px; color: rgba(255, 255, 255, .74); max-width: 62ch; }
    html[data-ui="modern"] .ib-cta { display: inline-flex; align-items: center; gap: 8px; padding: 10px 20px; border-radius: 99px; font-size: 14px; font-weight: 600; color: #fff !important; background: rgba(255, 255, 255, .16); border: 1px solid rgba(255, 255, 255, .3); border-top-color: rgba(255, 255, 255, .6); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3), 0 10px 26px rgba(0, 0, 0, .25); transition: transform .2s cubic-bezier(.3, 1.4, .5, 1), background .2s; }
    html[data-ui="modern"] .ib-cta:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .26); }

    {{-- Hub --}}
    html[data-ui="modern"] .ib-hub { position: relative; display: grid; grid-template-columns: auto minmax(0, 1fr) minmax(120px, 220px) auto; align-items: center; gap: 8px 22px; padding: 16px 24px 16px 18px; border-radius: 24px; overflow: hidden; border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .34); background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30))); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); box-shadow: 0 24px 60px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .12); animation: ib-rise .6s cubic-bezier(.2, .8, .2, 1) backwards .06s; }
    html[data-ui="modern"] .ib-hub::after { content: ""; position: absolute; inset: auto 0 0 0; height: 2px; background: linear-gradient(90deg, transparent, var(--ib-c, #f4f4f5), transparent); opacity: .7; }
    html[data-ui="modern"] .ib-hub[data-health="live"] { --ib-c: #34d399; }
    html[data-ui="modern"] .ib-hub[data-health="warn"] { --ib-c: #fbbf24; }
    html[data-ui="modern"] .ib-hub[data-health="off"] { --ib-c: #a1a1aa; }
    html[data-ui="modern"] .ib-hub__core { width: 92px; height: 92px; filter: drop-shadow(0 0 14px var(--ib-c, #f4f4f5)); }
    html[data-ui="modern"] .ib-hub__ring { fill: none; stroke: var(--ib-c, #f4f4f5); stroke-width: 1.6; stroke-dasharray: 6 9; opacity: .7; transform-origin: 60px 60px; animation: ib-spin 24s linear infinite; }
    html[data-ui="modern"] .ib-hub__ring--b { stroke-dasharray: 3 7; opacity: .5; animation-duration: 16s; animation-direction: reverse; }
    html[data-ui="modern"] .ib-hub__disc { fill: rgba(0, 0, 0, .55); stroke: var(--ib-c, #f4f4f5); stroke-width: 2; }
    html[data-ui="modern"] .ib-hub__txt { fill: #fff; font: 700 15px system-ui, sans-serif; letter-spacing: .06em; }
    html[data-ui="modern"] .ib-hub__body { display: grid; gap: 4px; min-width: 0; }
    html[data-ui="modern"] .ib-hub__body strong { font-size: 18px; color: #fff; }
    html[data-ui="modern"] .ib-hub__body span { font-size: 13px; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .ib-hub__wave { width: 100%; height: 40px; }
    html[data-ui="modern"] .ib-hub__wave path { fill: none; stroke: var(--ib-c, #f4f4f5); stroke-width: 1.8; stroke-linecap: round; stroke-dasharray: 8 6; animation: ib-flow 1.6s linear infinite; filter: drop-shadow(0 0 5px var(--ib-c, #f4f4f5)); }
    html[data-ui="modern"] .ib-hub[data-health="off"] .ib-hub__wave path { animation: none; opacity: .4; }
    html[data-ui="modern"] .ib-hub__stats { list-style: none; margin: 0; padding: 0; display: flex; gap: 8px; }
    html[data-ui="modern"] .ib-hub__stats li { display: grid; justify-items: center; min-width: 86px; padding: 8px 12px; border-radius: 14px; border: 1px solid rgba(255, 255, 255, .12); background: rgba(255, 255, 255, .06); font-size: 11.5px; color: rgba(255, 255, 255, .72); text-align: center; line-height: 1.25; }
    html[data-ui="modern"] .ib-hub__stats strong { font-size: 24px; line-height: 1.1; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ib-hub__stats li[data-tone="live"] strong { color: #34d399; }
    html[data-ui="modern"] .ib-hub__stats li[data-tone="warn"] strong { color: #fbbf24; }

    {{-- Rack and spine --}}
    html[data-ui="modern"] .ib-rack { position: relative; display: grid; gap: 14px; padding: 4px 0 4px 64px; }
    html[data-ui="modern"] .ib-rack__spine { position: absolute; left: 27px; top: -22px; bottom: 36px; width: 4px; border-radius: 4px; background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .ib-rack__spine[data-live="1"] { background: repeating-linear-gradient(0deg, rgba(52, 211, 153, .15) 0 10px, #34d399 10px 16px); background-size: 4px 32px; animation: ib-up 1.2s linear infinite; box-shadow: 0 0 12px rgba(52, 211, 153, .55); }

    {{-- A module --}}
    html[data-ui="modern"] .ib-unit { position: relative; animation: ib-rise .55s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(var(--i, 0) * 70ms + 120ms); --ib-c: #a1a1aa; }
    html[data-ui="modern"] .ib-unit[data-tone="live"] { --ib-c: #34d399; }
    html[data-ui="modern"] .ib-unit[data-tone="warn"] { --ib-c: #fbbf24; }
    html[data-ui="modern"] .ib-unit__cable { position: absolute; left: -38px; top: 38px; width: 38px; height: 4px; border-radius: 4px; background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .ib-unit__cable::before { content: ""; position: absolute; left: -6px; top: -4px; width: 12px; height: 12px; border-radius: 50%; background: #0b0b0f; border: 2px solid var(--ib-c); }
    html[data-ui="modern"] .ib-unit__cable::after { content: ""; position: absolute; right: -4px; top: -3px; width: 10px; height: 10px; border-radius: 3px; background: var(--ib-c); opacity: .85; }
    html[data-ui="modern"] .ib-unit__cable i { position: absolute; inset: 0; border-radius: 4px; }
    html[data-ui="modern"] .ib-unit[data-tone="live"] .ib-unit__cable i, html[data-ui="modern"] .ib-unit[data-tone="warn"] .ib-unit__cable i { background: repeating-linear-gradient(270deg, rgba(255, 255, 255, .0) 0 8px, var(--ib-c) 8px 14px); background-size: 22px 4px; animation: ib-left 1s linear infinite; box-shadow: 0 0 10px var(--ib-c); }
    html[data-ui="modern"] .ib-unit[data-tone="warn"] .ib-unit__cable i { animation-duration: 2.4s; }
    html[data-ui="modern"] .ib-drawer { border-radius: 20px; overflow: hidden; border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .32); background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30))); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); box-shadow: 0 16px 40px rgba(0, 0, 0, .3), inset 3px 0 0 var(--ib-c); transition: box-shadow .3s, border-color .3s; }
    html[data-ui="modern"] .ib-unit[data-tone="live"] .ib-drawer:hover, html[data-ui="modern"] .ib-drawer[open] { border-color: rgba(255, 255, 255, .28); box-shadow: 0 20px 50px rgba(0, 0, 0, .4), inset 3px 0 0 var(--ib-c), 0 0 28px color-mix(in srgb, var(--ib-c) 22%, transparent); }
    html[data-ui="modern"] .ib-face { list-style: none; cursor: pointer; display: grid; grid-template-columns: auto auto minmax(0, 1fr) auto auto; align-items: center; gap: 16px; padding: 16px 20px; min-height: 80px; }
    html[data-ui="modern"] .ib-face::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .ib-face:focus-visible { outline: 2px solid #f4f4f5; outline-offset: -3px; border-radius: 20px; }
    html[data-ui="modern"] .ib-led { width: 14px; height: 14px; border-radius: 50%; background: var(--ib-c); box-shadow: 0 0 0 3px rgba(0, 0, 0, .45), 0 0 12px var(--ib-c); flex: none; }
    html[data-ui="modern"] .ib-unit[data-tone="live"] .ib-led { animation: ib-blink 2.6s ease-in-out infinite; }
    html[data-ui="modern"] .ib-unit[data-tone="warn"] .ib-led { animation: ib-blink 1s steps(2, jump-none) infinite; }
    html[data-ui="modern"] .ib-unit[data-tone="off"] .ib-led { box-shadow: 0 0 0 3px rgba(0, 0, 0, .45); opacity: .55; }
    html[data-ui="modern"] .ib-logo { display: grid; place-items: center; width: 52px; height: 52px; border-radius: 15px; color: var(--ib-c); background: radial-gradient(circle at 30% 20%, rgba(255, 255, 255, .16), rgba(255, 255, 255, .03)); border: 1px solid rgba(255, 255, 255, .16); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .2), 0 6px 16px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .ib-face__name { display: grid; gap: 3px; min-width: 0; }
    html[data-ui="modern"] .ib-face__name strong { font-size: 17px; color: #fff; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ib-face__name small { font-size: 12.5px; color: rgba(255, 255, 255, .68); }
    html[data-ui="modern"] .ib-unit[data-tone="live"] [data-state-badge] { color: #34d399; }
    html[data-ui="modern"] .ib-unit[data-tone="warn"] [data-state-badge] { color: #fbbf24; }
    html[data-ui="modern"] .ib-vu { display: inline-flex; align-items: flex-end; gap: 3px; height: 28px; }
    html[data-ui="modern"] .ib-vu i { width: 4px; height: 4px; border-radius: 2px; background: rgba(255, 255, 255, .22); transform-origin: bottom; }
    html[data-ui="modern"] .ib-unit[data-tone="live"] .ib-vu i { background: var(--ib-c); height: 26px; animation: ib-vu 1.3s ease-in-out infinite; }
    html[data-ui="modern"] .ib-vu i:nth-child(2) { animation-delay: -.2s; } html[data-ui="modern"] .ib-vu i:nth-child(3) { animation-delay: -.55s; } html[data-ui="modern"] .ib-vu i:nth-child(4) { animation-delay: -.9s; } html[data-ui="modern"] .ib-vu i:nth-child(5) { animation-delay: -.35s; } html[data-ui="modern"] .ib-vu i:nth-child(6) { animation-delay: -.75s; }
    html[data-ui="modern"] .ib-face__open { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border-radius: 99px; font-size: 13px; color: rgba(255, 255, 255, .86); border: 1px solid rgba(255, 255, 255, .16); background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .ib-face__open .ds-icon { transition: transform .3s; }
    html[data-ui="modern"] .ib-drawer[open] .ib-face__open .ds-icon { transform: rotate(180deg); }
    html[data-ui="modern"] .ib-drawer__body { display: grid; gap: 12px; padding: 4px 20px 20px 86px; border-top: 1px solid rgba(255, 255, 255, .08); animation: ib-slide .4s cubic-bezier(.2, .9, .25, 1); background: repeating-linear-gradient(90deg, rgba(255, 255, 255, .025) 0 2px, transparent 2px 9px); }
    html[data-ui="modern"] .ib-drawer__body > :first-child { margin-top: 14px; }
    html[data-ui="modern"] .ib-note { margin: 0; font-size: 13px; line-height: 1.5; color: rgba(255, 255, 255, .84); padding: 10px 14px; border-radius: 12px; border: 1px solid rgba(255, 255, 255, .12); background: rgba(255, 255, 255, .05); overflow-wrap: anywhere; }
    html[data-ui="modern"] .ib-note--warn { border-color: rgba(251, 191, 36, .45); color: #fde68a; }
    html[data-ui="modern"] .ib-note--bad { border-color: rgba(251, 113, 133, .5); color: #fecdd3; }
    html[data-ui="modern"] .ib-note em { color: rgba(255, 255, 255, .6); font-style: normal; }
    html[data-ui="modern"] .ib-pill { padding: 1px 9px; border-radius: 99px; font-size: 12px; background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .ib-pill[data-level="green"] { color: #34d399; } html[data-ui="modern"] .ib-pill[data-level="amber"] { color: #fbbf24; } html[data-ui="modern"] .ib-pill[data-level="red"] { color: #fb7185; }
    html[data-ui="modern"] .ib-tech { display: inline; font-size: 12px; } html[data-ui="modern"] .ib-tech summary { display: inline; cursor: pointer; color: rgba(255, 255, 255, .62); }
    html[data-ui="modern"] .ib-tech code { display: block; margin-top: 4px; padding: 8px 10px; border-radius: 8px; background: rgba(0, 0, 0, .45); color: #e4e4e7; font-size: 11.5px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ib-actions { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .ib-actions form { margin: 0; }
    html[data-ui="modern"] .ib-btn { display: inline-flex; align-items: center; gap: 7px; padding: 9px 16px; border-radius: 12px; font-size: 13.5px; font-weight: 600; cursor: pointer; color: #fff !important; background: rgba(255, 255, 255, .09); border: 1px solid rgba(255, 255, 255, .2); border-bottom-width: 3px; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .18); transition: transform .15s, background .2s, border-color .2s; }
    html[data-ui="modern"] .ib-btn:hover { background: rgba(255, 255, 255, .18); transform: translateY(-1px); }
    html[data-ui="modern"] .ib-btn:active { transform: translateY(1px); border-bottom-width: 1px; }
    html[data-ui="modern"] .ib-btn--primary { background: rgba(255, 255, 255, .22); border-color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .ib-btn--danger { background: rgba(251, 113, 133, .16); border-color: rgba(251, 113, 133, .55); }
    html[data-ui="modern"] .ib-btn--sm { padding: 4px 10px; font-size: 12px; border-radius: 9px; }

    {{-- Empty states --}}
    html[data-ui="modern"] .ib-empty { display: flex; align-items: center; gap: 18px; padding: 26px 28px; border-radius: 20px; border: 1px dashed rgba(255, 255, 255, .28); background: rgba(255, 255, 255, .04); color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .ib-empty div { display: grid; gap: 4px; } html[data-ui="modern"] .ib-empty strong { color: #fff; font-size: 16px; } html[data-ui="modern"] .ib-empty span { font-size: 13px; color: rgba(255, 255, 255, .65); }
    html[data-ui="modern"] .ib-empty--slim { padding: 16px 20px; }

    {{-- Blocks --}}
    html[data-ui="modern"] .ib-block { display: grid; gap: 14px; padding: 4px 0 0; animation: ib-rise .6s cubic-bezier(.2, .8, .2, 1) backwards .2s; }
    html[data-ui="modern"] .ib-block > h3 { display: flex; align-items: center; gap: 10px; font-size: 1.35rem; }
    html[data-ui="modern"] .ib-block__hint { margin: -6px 0 0; font-size: 13.5px; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .ib-slots { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 12px; }
    html[data-ui="modern"] .ib-slot { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 14px; padding: 14px 16px; border-radius: 18px; border: 1px dashed rgba(255, 255, 255, .3); background: rgba(6, 8, 12, calc(.35 + var(--mu-frost, 0) * .25)); transition: transform .2s cubic-bezier(.3, 1.4, .5, 1), border-color .2s, background .2s; animation: ib-rise .5s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(var(--i, 0) * 40ms + 200ms); }
    html[data-ui="modern"] .ib-slot:hover { transform: translateY(-3px); border-style: solid; border-color: rgba(255, 255, 255, .6); background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .ib-slot__jack { display: grid; place-items: center; width: 44px; height: 44px; border-radius: 50%; color: rgba(255, 255, 255, .8); background: rgba(0, 0, 0, .5); border: 2px solid rgba(255, 255, 255, .22); box-shadow: inset 0 3px 8px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .ib-slot:hover .ib-slot__jack { color: #f4f4f5; border-color: #f4f4f5; }
    html[data-ui="modern"] .ib-slot__text { display: grid; gap: 3px; min-width: 0; } html[data-ui="modern"] .ib-slot__text strong { color: #fff; font-size: 15px; }
    html[data-ui="modern"] .ib-slot__text small { display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; font-size: 12px; line-height: 1.4; color: rgba(255, 255, 255, .66); }
    html[data-ui="modern"] .ib-slot__add { display: inline-flex; align-items: center; gap: 5px; padding: 6px 12px; border-radius: 99px; font-size: 12.5px; font-weight: 600; color: #fff; border: 1px solid rgba(255, 255, 255, .26); background: rgba(255, 255, 255, .08); }

    {{-- Routing matrix --}}
    html[data-ui="modern"] .ib-matrix-form { display: grid; gap: 14px; justify-items: start; max-width: 100%; }
    html[data-ui="modern"] .ib-matrix { width: 100%; overflow-x: auto; border-radius: 20px; padding: 6px 8px; border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .3); background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30))); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); }
    html[data-ui="modern"] .ib-matrix__row { display: grid; grid-template-columns: minmax(220px, 1fr) repeat(var(--cols), minmax(92px, 130px)); align-items: center; gap: 4px; padding: 10px 8px; border-top: 1px solid rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .ib-matrix__row:first-child { border-top: 0; }
    html[data-ui="modern"] .ib-matrix__row:not(.ib-matrix__row--head):hover { background: rgba(255, 255, 255, .05); border-radius: 12px; }
    html[data-ui="modern"] .ib-matrix__col { text-align: center; font-size: 12px; font-weight: 600; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; padding: 0 4px; }
    html[data-ui="modern"] .ib-matrix__event { display: grid; gap: 2px; min-width: 0; } html[data-ui="modern"] .ib-matrix__event strong { font-size: 14px; color: #fff; }
    html[data-ui="modern"] .ib-matrix__event small { font-size: 12px; color: rgba(255, 255, 255, .62); line-height: 1.35; }
    html[data-ui="modern"] .ib-jack { position: relative; display: grid; place-items: center; height: 40px; cursor: pointer; }
    html[data-ui="modern"] .ib-jack input { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; margin: 0; }
    html[data-ui="modern"] .ib-jack__dot { width: 26px; height: 26px; border-radius: 50%; background: rgba(0, 0, 0, .55); border: 2px solid rgba(255, 255, 255, .28); box-shadow: inset 0 3px 7px rgba(0, 0, 0, .7); transition: background .2s, box-shadow .2s, border-color .2s, transform .2s cubic-bezier(.3, 1.6, .5, 1); }
    html[data-ui="modern"] .ib-jack:hover .ib-jack__dot { border-color: rgba(255, 255, 255, .6); transform: scale(1.1); }
    html[data-ui="modern"] .ib-jack input:checked + .ib-jack__dot { background: radial-gradient(circle at 35% 30%, #d4d4d8, #f4f4f5 55%, #d4d4d8); border-color: #f4f4f5; box-shadow: 0 0 14px rgba(255, 255, 255, .8), 0 0 0 4px rgba(255, 255, 255, .18); }
    html[data-ui="modern"] .ib-jack input:focus-visible + .ib-jack__dot { outline: 2px solid #fff; outline-offset: 3px; }

    {{-- Signal log --}}
    html[data-ui="modern"] .ib-log { list-style: none; margin: 0; padding: 6px 8px; border-radius: 20px; border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .3); background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30))); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); }
    html[data-ui="modern"] .ib-log__row { display: grid; grid-template-columns: auto 128px minmax(120px, 1.1fr) minmax(100px, .9fr) 108px minmax(160px, 1.6fr); align-items: start; gap: 6px 14px; padding: 11px 12px; border-top: 1px solid rgba(255, 255, 255, .07); font-size: 13px; color: rgba(255, 255, 255, .86); --ib-c: #a1a1aa; }
    html[data-ui="modern"] .ib-log__row:first-child { border-top: 0; }
    html[data-ui="modern"] .ib-log__row[data-tone="live"] { --ib-c: #34d399; } html[data-ui="modern"] .ib-log__row[data-tone="warn"] { --ib-c: #fbbf24; } html[data-ui="modern"] .ib-log__row[data-tone="bad"] { --ib-c: #fb7185; }
    html[data-ui="modern"] .ib-led--sm { width: 10px; height: 10px; margin-top: 4px; }
    html[data-ui="modern"] .ib-log__time { color: rgba(255, 255, 255, .62); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ib-log__event { color: #fff; font-weight: 600; }
    html[data-ui="modern"] .ib-log__to { display: inline-flex; align-items: center; gap: 5px; min-width: 0; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ib-log__status { color: var(--ib-c); font-weight: 600; } html[data-ui="modern"] .ib-log__status small { color: rgba(255, 255, 255, .55); font-weight: 400; }
    html[data-ui="modern"] .ib-log__detail { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; font-size: 12px; color: rgba(255, 255, 255, .66); overflow-wrap: anywhere; }
    html[data-ui="modern"] .ib-log__retry { margin: 0; }

    {{-- Phones and narrow windows --}}
    @container ibay (max-width: 960px) {
        html[data-ui="modern"] .ib-hub { grid-template-columns: auto minmax(0, 1fr); }
        html[data-ui="modern"] .ib-hub__wave { display: none; }
        html[data-ui="modern"] .ib-hub__stats { grid-column: 1 / -1; flex-wrap: wrap; }
        html[data-ui="modern"] .ib-log__row { grid-template-columns: auto 1fr auto; }
        html[data-ui="modern"] .ib-log__event, html[data-ui="modern"] .ib-log__to, html[data-ui="modern"] .ib-log__detail { grid-column: 2 / -1; }
        html[data-ui="modern"] .ib-log__time { grid-column: 2; } html[data-ui="modern"] .ib-log__status { grid-column: 3; grid-row: 1; }
    }
    @container ibay (max-width: 640px) {
        html[data-ui="modern"] .ib-rack { padding-left: 34px; }
        html[data-ui="modern"] .ib-rack__spine { left: 12px; }
        html[data-ui="modern"] .ib-unit__cable { left: -24px; width: 24px; }
        html[data-ui="modern"] .ib-face { grid-template-columns: auto minmax(0, 1fr) auto; gap: 12px; padding: 14px; }
        html[data-ui="modern"] .ib-logo, html[data-ui="modern"] .ib-vu { display: none; }
        html[data-ui="modern"] .ib-face__open > span { display: none; }
        html[data-ui="modern"] .ib-drawer__body { padding: 4px 14px 16px; }
        html[data-ui="modern"] .ib-hub__core { width: 64px; height: 64px; }
    }
    @media (max-width: 700px) {
        html[data-ui="modern"] .ib-rack { padding-left: 34px; }
        html[data-ui="modern"] .ib-rack__spine { left: 12px; }
        html[data-ui="modern"] .ib-unit__cable { left: -24px; width: 24px; }
    }

    @keyframes ib-rise { from { opacity: 0; transform: translateY(16px); } }
    @keyframes ib-slide { from { opacity: 0; transform: translateX(-36px); clip-path: inset(0 100% 0 0); } to { clip-path: inset(0 0 0 0); } }
    @keyframes ib-spin { to { transform: rotate(360deg); } }
    @keyframes ib-flow { to { stroke-dashoffset: -28; } }
    @keyframes ib-up { to { background-position-y: -32px; } }
    @keyframes ib-left { to { background-position-x: -22px; } }
    @keyframes ib-blink { 50% { opacity: .45; box-shadow: 0 0 0 3px rgba(0, 0, 0, .45), 0 0 3px var(--ib-c); } }
    @keyframes ib-vu { 0%, 100% { transform: scaleY(.18); } 35% { transform: scaleY(1); } 65% { transform: scaleY(.5); } }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.ib-head, .ib-hub, .ib-unit, .ib-block, .ib-slot, .ib-drawer__body, .ib-hub__ring, .ib-hub__wave path, .ib-rack__spine, .ib-unit__cable i, .ib-led, .ib-vu i) { animation: none !important; }
        html[data-ui="modern"] .ib-vu i { transform: scaleY(.6); }
    }
</style>
