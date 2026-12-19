{{--
    Modern view, GPO page, Status and name: "The control panel". The computer part and the user part as two large switch tiles (one form, the same
    computer and user fields as the classic selects, saved with one Save), and the object's details (identifier, created, changed, directory entry) as an
    inset list. Export, Copy, Rename and Delete stay the page's own cards, laid out as an action grid with Delete marked in red (the typed-name
    confirmation is unchanged). Reads $gpo, $editable, $guidUrl. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
<section class="mu-only gl-app gl-panel" data-mu-desk="gpo-tab-status" aria-label="Status and details">
    <div class="gl-pn__tiles">
        @if ($editable)
            <form method="POST" action="{{ route('admin.gpo.status', $guidUrl) }}" class="gl-pn__form" data-gpo-status-form-modern>@csrf
                <div class="gl-pn__tiles">
                    @foreach ([['computer', 'Computer part', 'monitor', $gpo->computerEnabled()], ['user', 'User part', 'user', $gpo->userEnabled()]] as $i => [$field, $label, $icon, $on])
                        <label class="gl-tile mu-lg gl-rise" style="--i: {{ $i + 1 }}" data-on="{{ $on ? 1 : 0 }}">
                            <input type="hidden" name="{{ $field }}" value="0">
                            <span class="gl-tile__ico"><x-icon :name="$icon" :size="26" /></span>
                            <span class="gl-tile__t"><strong>{{ $label }}</strong><small data-gl-state>{{ $on ? 'On' : 'Off' }}</small></span>
                            <input type="checkbox" role="switch" name="{{ $field }}" value="1" @checked($on) data-gl-tile>
                        </label>
                    @endforeach
                </div>
                <p class="gl-sub gl-rise" style="--i: 3">Turning a part off makes every PC skip it, wherever the GPO is linked. Faster than unlinking, and easy to undo.</p>
                <div><button type="submit" class="gl-btn" data-primary><x-icon name="circle-check" :size="16" /><span>Save</span></button></div>
            </form>
        @else
            <div class="gl-pn__tiles">
                @foreach ([['Computer part', 'monitor', $gpo->computerEnabled()], ['User part', 'user', $gpo->userEnabled()]] as $i => [$label, $icon, $on])
                    <div class="gl-tile mu-lg gl-rise" style="--i: {{ $i + 1 }}" data-on="{{ $on ? 1 : 0 }}">
                        <span class="gl-tile__ico"><x-icon :name="$icon" :size="26" /></span>
                        <span class="gl-tile__t"><strong>{{ $label }}</strong><small>{{ $on ? 'On' : 'Off' }}</small></span>
                        <span class="gl-pill" data-tone="{{ $on ? 'ok' : 'warn' }}">{{ $on ? 'On' : 'Off' }}</span>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    <ul class="gl-list mu-lg gl-rise" style="--i: 3" data-gl-details>
        <li class="gl-row gl-row--flat"><span class="gl-pn__k">Identifier</span><code class="gl-wrap" translate="no">{{ $gpo->guid }}</code></li>
        <li class="gl-row gl-row--flat"><span class="gl-pn__k">Created</span><span translate="no">{{ $gpo->created?->setTimezone(config('app.timezone'))->format('Y-m-d H:i') ?? '-' }}</span></li>
        <li class="gl-row gl-row--flat"><span class="gl-pn__k">Changed</span><span translate="no">{{ $gpo->changed?->setTimezone(config('app.timezone'))->format('Y-m-d H:i') ?? '-' }}</span></li>
        <li class="gl-row gl-row--flat"><span class="gl-pn__k">Directory entry</span><code class="gl-wrap" translate="no">{{ $gpo->dn }}</code></li>
    </ul>
</section>

<script>
(function () {
    document.querySelectorAll('[data-mu-desk="gpo-tab-status"] [data-gl-tile]').forEach(function (box) {
        box.addEventListener('change', function () {
            var tile = box.closest('.gl-tile');
            tile.setAttribute('data-on', box.checked ? '1' : '0');
            var s = tile.querySelector('[data-gl-state]');
            if (s) { s.textContent = box.checked ? (s.getAttribute('data-on-text') || 'On') : (s.getAttribute('data-off-text') || 'Off'); }
        });
    });
})();
</script>

<style>
    html[data-ui="modern"] .gl-pn__tiles { display: grid; gap: 14px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 300px), 1fr)); }
    html[data-ui="modern"] .gl-pn__form { display: grid; gap: 14px; }
    html[data-ui="modern"] .gl-tile { display: flex; align-items: center; gap: 16px; padding: 22px 24px; border-radius: var(--lg-r-xl); cursor: pointer; min-width: 0; transition: transform .35s var(--lg-spring), box-shadow .35s; }
    html[data-ui="modern"] div.gl-tile { cursor: default; }
    html[data-ui="modern"] .gl-tile:hover { transform: translateY(-2px); }
    html[data-ui="modern"] .gl-tile__ico { display: grid; place-items: center; width: 52px; height: 52px; border-radius: 16px; background: var(--lg-control); border: 1px solid var(--lg-border); color: var(--lg-text-2); flex: none; transition: background .35s var(--lg-spring), color .35s; }
    html[data-ui="modern"] .gl-tile[data-on="1"] .gl-tile__ico { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .gl-tile__t { display: grid; gap: 2px; flex: 1; min-width: 0; }
    html[data-ui="modern"] .gl-tile__t strong { color: #fff; font-size: 1.15rem; letter-spacing: -.02em; }
    html[data-ui="modern"] .gl-tile__t small { font-size: 12px; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-tile[data-on="1"] .gl-tile__t small { color: var(--lg-ok); }
    html[data-ui="modern"] .gl-pn__k { flex: 0 0 160px; font-size: 12px; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-panel [data-gl-details] code { min-width: 0; flex: 1; }

    {{-- The other cards as an action grid --}}
    html[data-ui="modern"] .gl-pane[data-gl-pane="status"] { display: grid; gap: 16px; }
    html[data-ui="modern"] .gl-pane[data-gl-pane="status"] > .gl-pn__actions { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr)); align-items: start; }
    html[data-ui="modern"] .gl-pn__actions > .ds-card { margin: 0 !important; }
    html[data-ui="modern"] .gl-pn__actions > .ds-card.border-rose-300 { box-shadow: var(--lg-edge), var(--lg-shadow), inset 0 3px 0 var(--lg-bad); }
    html[data-ui="modern"] .gl-pn__actions .ds-field { flex: 1 1 200px; }
    @media (max-width: 640px) { html[data-ui="modern"] .gl-tile { padding: 16px; } html[data-ui="modern"] .gl-pn__k { flex-basis: 100%; } }
</style>
