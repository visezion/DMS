{{--
    Modern view, Assets > Client management ("the roll call"): the devices as a roll at a desk: a presence dot, the last thing deployed to them
    as a speech bubble and the three jump buttons (device, assign software, deploy updates). A strip counts matched, active and inactive
    clients. Included by admin/assets/client-management.blade.php; reads $clients, $metrics and $searchQuery from that view. Same search (q)
    and links; the classic blocks stay in the page (data-acl-classic) and are hidden here.
--}}
<section class="mu-only mu-ak mu-acl" data-mu-desk="assets-clients" aria-label="Client management">
    <header class="mu-acl-head mu-lg" style="--i: 0">
        <div>
            <p class="mu-ak-eyebrow">Client Operations</p>
            <h2 class="mu-ak-title">Track activity and link assets to deployment</h2>
            <p class="mu-ak-sub">Manage endpoint state, review deployment touchpoints, and jump directly into package/job workflows.</p>
        </div>
        <form method="get" action="{{ route('admin.assets.clients') }}" class="mu-acl-search" data-mu-search>
            <label><x-icon name="search" :size="16" /><input type="search" name="q" value="{{ $searchQuery }}" placeholder="Search host, serial, OS" aria-label="Search"></label>
            <button class="mu-ak-btn mu-ak-btn--primary" type="submit">Search</button>
        </form>
        <dl class="mu-acl-count" data-mu-metrics>
            <div><dt>Matched Clients</dt><dd translate="no">{{ $metrics['matched_total'] }}</dd></div>
            <div data-s="ok"><dt>Active</dt><dd translate="no">{{ $metrics['active_total'] }}</dd></div>
            <div data-s="warn"><dt>Inactive</dt><dd translate="no">{{ $metrics['inactive_total'] }}</dd></div>
        </dl>
    </header>

    @if ($clients->isEmpty())
        <div class="mu-ak-empty mu-lg" style="--i: 1"><x-icon name="laptop" :size="34" /><strong>No clients found for this filter.</strong></div>
    @else
        <ol class="mu-acl-roll" data-mu-clients>
            @foreach ($clients as $client)
                <li class="mu-acl-row mu-lg" style="--i: {{ min($loop->index, 14) + 1 }}">
                    <span class="mu-acl-who">
                        <i class="mu-ak-dot" data-s="{{ $client->is_active ? 'ok' : 'warn' }}"></i>
                        <span>
                            <b translate="no">{{ $client->hostname }}</b>
                            <small><span translate="no">{{ $client->os_name }} {{ $client->os_version }}</span> | <span>Agent</span> <span translate="no">{{ $client->agent_version }}</span></small>
                            <small><span>SN:</span> <span translate="no">{{ $client->serial_number ?: 'n/a' }}</span></small>
                        </span>
                    </span>
                    <span class="mu-acl-state">
                        <b>{{ $client->is_active ? 'Active' : 'Inactive' }}</b>
                        <small><span>Last seen</span> @if ($client->last_seen_at)<span translate="no">{{ $client->last_seen_at->diffForHumans() }}</span>@else<span>never</span>@endif</small>
                        <small><span>Inventory</span> @if ($client->inventory_updated_at !== '')<span translate="no">{{ $client->inventory_updated_at }}</span>@else<span>n/a</span>@endif</small>
                    </span>
                    <span class="mu-acl-sw"><b translate="no">{{ $client->software_count }}</b> <small>title(s)</small></span>
                    <span class="mu-acl-dep">
                        @if ($client->last_deployment_type !== '')
                            <span class="mu-acl-bubble"><b>{{ \App\Support\Admin\JobTypeLabel::label($client->last_deployment_type) }}</b>
                                <small><span>Status</span> <span>{{ \App\Support\Admin\JobTypeLabel::statusLabel($client->last_deployment_status !== '' ? $client->last_deployment_status : 'unknown') }}</span> <i aria-hidden="true">/</i> @if ($client->last_deployment_at)<span translate="no">{{ \Carbon\Carbon::parse($client->last_deployment_at)->diffForHumans() }}</span>@else<span>n/a</span>@endif</small></span>
                        @else
                            <small>No deployment activity</small>
                        @endif
                    </span>
                    <span class="mu-acl-go">
                        <a class="mu-ak-btn mu-ak-btn--sm" href="{{ route('admin.devices.show', $client->id) }}">Device</a>
                        <a class="mu-ak-btn mu-ak-btn--sm" href="{{ route('admin.packages') }}">Assign Software</a>
                        <a class="mu-ak-btn mu-ak-btn--sm" href="{{ route('admin.jobs') }}">Deploy Updates</a>
                    </span>
                </li>
            @endforeach
        </ol>
        @if (method_exists($clients, 'links'))<div class="mu-ak-pager" style="--i: 2">{{ $clients->links() }}</div>@endif
    @endif
</section>

<style>
    html[data-ui="modern"] [data-acl-classic] { display: none !important; }
    html[data-ui="modern"] .mu-acl-head { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 16px 24px; align-items: end; padding: 24px 28px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mu-acl-head > div:first-child { display: grid; gap: 6px; }
    html[data-ui="modern"] .mu-acl-count { display: flex; gap: 10px; grid-column: 1 / -1; }
    html[data-ui="modern"] .mu-acl-count > div { flex: 1 1 0; padding: 12px 16px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .25); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-acl-count dt { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-acl-count dd { font-size: 28px; font-weight: 700; letter-spacing: -.035em; }
    html[data-ui="modern"] .mu-acl-count [data-s="ok"] dd { color: var(--lg-ok); }
    html[data-ui="modern"] .mu-acl-count [data-s="warn"] dd { color: var(--lg-warn); }
    html[data-ui="modern"] .mu-acl-search { display: flex; gap: 8px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-acl-search label { display: flex; align-items: center; gap: 8px; padding: 0 14px; min-height: 38px; border-radius: 99px; background: rgba(0, 0, 0, .3); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-acl-search input { background: none; border: 0; outline: none; color: var(--lg-text); font: 500 14px var(--lg-font); width: 220px; max-width: 100%; }
    html[data-ui="modern"] .mu-acl-roll { display: grid; gap: 10px; }
    html[data-ui="modern"] .mu-acl-row { display: grid; grid-template-columns: minmax(0, 2.2fr) minmax(0, 1.3fr) 70px minmax(0, 1.6fr) auto; gap: 16px; align-items: center; padding: 14px 20px; border-radius: var(--lg-r-lg); animation: mu-ak-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 45ms); transition: transform .4s var(--lg-spring); }
    html[data-ui="modern"] .mu-acl-row:hover { transform: translateX(4px); }
    html[data-ui="modern"] .mu-acl-row small { display: block; font-size: 12px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-acl-row b { font-size: 15px; letter-spacing: -.01em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-acl-who { display: flex; gap: 12px; align-items: flex-start; min-width: 0; }
    html[data-ui="modern"] .mu-acl-who .mu-ak-dot { margin-top: 6px; }
    html[data-ui="modern"] .mu-acl-who > span { min-width: 0; display: grid; gap: 2px; }
    html[data-ui="modern"] .mu-acl-sw { text-align: center; } html[data-ui="modern"] .mu-acl-sw b { font-size: 20px; display: block; }
    html[data-ui="modern"] .mu-acl-bubble { display: grid; gap: 2px; padding: 8px 14px; border-radius: 16px 16px 16px 4px; background: var(--lg-control); }
    html[data-ui="modern"] .mu-acl-go { display: flex; flex-wrap: wrap; gap: 6px; justify-content: flex-end; }
    @media (max-width: 1100px) { html[data-ui="modern"] .mu-acl-row { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } html[data-ui="modern"] .mu-acl-go { grid-column: 1 / -1; justify-content: flex-start; } }
    @media (max-width: 560px) { html[data-ui="modern"] .mu-acl-head { padding: 18px; grid-template-columns: minmax(0, 1fr); } html[data-ui="modern"] .mu-acl-row { grid-template-columns: minmax(0, 1fr); } html[data-ui="modern"] .mu-acl-count { flex-wrap: wrap; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-acl-row { animation: none; transition: none; } }
</style>
