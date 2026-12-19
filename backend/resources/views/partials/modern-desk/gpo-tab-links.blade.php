{{--
    Modern view, GPO page, Links: "The link map". The GPO as a node at the top with a rail down to every container it is linked to; each container is a
    card with its precedence as a row of dots ("order n of m"), the state (on, turned off, enforced) and its own controls: the Enforced and Turned off
    switches with Save (and the domain-wide confirmation where it applies), Move up and Move down, Unlink with its confirmation. Same routes, same field
    names as the classic table. The "Link to a container" form below stays the page's own form. Reads $links, $guid, $gpo, $baseDn, $canWrite.
    Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
<section class="mu-only gl-app gl-linkmap" data-mu-desk="gpo-tab-links" aria-label="Where this GPO is linked">
    <div class="gl-map__root mu-lg gl-rise" style="--i: 1">
        <x-icon name="scroll-text" :size="20" />
        <div><strong translate="no">{{ $gpo?->name ?? $guid }}</strong><small>Order 1 on a container wins when two GPOs there set the same thing. Enforced links also apply below containers that block inheritance.</small></div>
    </div>

    @if ($links === [])
        <section class="gl-card mu-lg gl-rise" style="--i: 2"><div class="gl-empty"><x-icon name="network" :size="28" /><strong>Not linked</strong><span>This GPO applies nowhere until you link it to the domain or an OU.</span></div></section>
    @else
        <ol class="gl-map__nodes">
            @foreach ($links as $l)
                @php
                    $glRoot = \App\Services\GroupPolicy\GpoRules::isDomainRoot($l['container']->dn, $baseDn);
                    $glSens = $glRoot || \App\Services\GroupPolicy\GpoRules::isDomainControllersOu($l['container']->dn, $baseDn);
                    $glTotal = count($l['container']->links);
                @endphp
                <li class="gl-node mu-lg gl-rise" style="--i: {{ min($loop->index + 2, 9) }}" data-gl-link="{{ $l['container']->dn }}">
                    <div class="gl-node__head">
                        <x-icon :name="$glRoot ? 'server' : 'folder'" :size="20" />
                        <div class="min-w-0">
                            <h3 translate="no">{{ $l['container']->name }}</h3>
                            <code class="gl-wrap" translate="no">{{ $l['container']->dn }}</code>
                        </div>
                    </div>
                    <div class="gl-node__state">
                        <span class="gl-dots" title="Order {{ $l['link']->order }} of {{ $glTotal }}" aria-label="{{ $l['link']->order }} of {{ $glTotal }}">
                            @for ($d = 1; $d <= min($glTotal, 12); $d++)<i @if ($d === $l['link']->order) data-on @endif></i>@endfor
                        </span>
                        <span class="gl-node__ord"><span translate="no">{{ $l['link']->order }}</span> of <span translate="no">{{ $glTotal }}</span></span>
                        @if ($l['link']->disabled())<span class="gl-pill" data-tone="warn">Turned off</span>@else<span class="gl-pill" data-tone="ok">On</span>@endif
                        @if ($l['link']->enforced())<span class="gl-pill">Enforced</span>@endif
                    </div>
                    @if ($canWrite)
                        <form method="POST" action="{{ route('admin.gpo.links.update') }}" class="gl-node__opts">@csrf
                            <input type="hidden" name="dn" value="{{ $l['container']->dn }}"><input type="hidden" name="guid" value="{{ $guid }}">
                            <label class="gl-sw"><span>Enforced</span><input type="checkbox" role="switch" name="enforced" value="1" @checked($l['link']->enforced())></label>
                            <label class="gl-sw"><span>Turned off</span><input type="checkbox" role="switch" name="disabled" value="1" @checked($l['link']->disabled())></label>
                            @if ($glSens)<label class="gl-sw gl-sw--ack"><span>I understand this affects {{ $glRoot ? 'every computer in the domain' : 'every domain controller' }}</span><input type="checkbox" role="switch" name="confirm_sensitive" value="1" required></label>@endif
                            <button type="submit" class="gl-btn" data-primary data-sm>Save</button>
                        </form>
                        <div class="gl-node__tools">
                            @foreach (['up' => 'Move up', 'down' => 'Move down'] as $dir => $label)
                                <form method="POST" action="{{ route('admin.gpo.links.move') }}">@csrf<input type="hidden" name="dn" value="{{ $l['container']->dn }}"><input type="hidden" name="guid" value="{{ $guid }}"><input type="hidden" name="direction" value="{{ $dir }}"><button type="submit" class="gl-btn" data-sm @disabled(($dir === 'up' && $l['link']->order === 1) || ($dir === 'down' && $l['link']->order === $glTotal))>{{ $dir === 'up' ? '↑' : '↓' }} <span>{{ $label }}</span></button></form>
                            @endforeach
                            <form method="POST" action="{{ route('admin.gpo.links.destroy') }}" onsubmit="return confirm('Remove this link? PCs in that container stop applying the GPO at their next refresh.')">@csrf
                                <input type="hidden" name="dn" value="{{ $l['container']->dn }}"><input type="hidden" name="guid" value="{{ $guid }}">
                                @if ($glSens)<input type="hidden" name="confirm_sensitive" value="1">@endif
                                <button type="submit" class="gl-btn" data-sm data-danger><x-icon name="trash-2" :size="14" /><span>Unlink</span></button>
                            </form>
                        </div>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
</section>

<style>
    html[data-ui="modern"] .gl-map__root { display: flex; align-items: center; gap: 14px; padding: 14px 22px; border-radius: 99px; max-width: min(760px, 100%); position: relative; }
    html[data-ui="modern"] .gl-map__root div { display: grid; gap: 2px; min-width: 0; }
    html[data-ui="modern"] .gl-map__root strong { color: #fff; font-size: 1.05rem; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-map__root small { color: var(--lg-text-2); font-size: 12.5px; }
    html[data-ui="modern"] .gl-map__nodes { position: relative; display: grid; gap: 14px; grid-template-columns: repeat(auto-fill, minmax(min(100%, 380px), 1fr)); padding-top: 22px; }
    html[data-ui="modern"] .gl-map__nodes::before { content: ""; position: absolute; top: 0; left: 40px; right: 40px; height: 1px; background: rgba(255, 255, 255, .28); }
    html[data-ui="modern"] .gl-node { position: relative; }
    html[data-ui="modern"] .gl-node::before { content: ""; position: absolute; top: -22px; left: 40px; width: 1px; height: 22px; background: rgba(255, 255, 255, .28); }
    html[data-ui="modern"] .gl-map__root { justify-self: start; }
    html[data-ui="modern"] .gl-map__root::after { content: ""; position: absolute; left: 40px; top: 100%; width: 1px; height: 22px; background: rgba(255, 255, 255, .28); }
    html[data-ui="modern"] .gl-node { display: grid; gap: 12px; padding: 16px 18px; border-radius: var(--lg-r-xl); min-width: 0; align-content: start; }
    html[data-ui="modern"] .gl-node__head { display: flex; gap: 12px; align-items: flex-start; }
    html[data-ui="modern"] .gl-node__head h3 { font-size: 1.08rem; font-weight: 650; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-node__head code { font-size: 11.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-node__state { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; }
    html[data-ui="modern"] .gl-node__ord { font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-dots { display: inline-flex; gap: 4px; }
    html[data-ui="modern"] .gl-dots i { width: 9px; height: 9px; border-radius: 50%; background: rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .gl-dots i[data-on] { background: #f4f4f5; box-shadow: 0 0 0 3px rgba(255, 255, 255, .18); }
    html[data-ui="modern"] .gl-node__opts { display: grid; gap: 0; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .1); overflow: hidden; }
    html[data-ui="modern"] .gl-node__opts > .gl-btn { margin: 10px 12px; justify-self: start; }
    html[data-ui="modern"] .gl-sw { display: flex; align-items: center; justify-content: space-between; gap: 14px; padding: 11px 14px; font-size: 13.5px; color: var(--lg-text); cursor: pointer; }
    html[data-ui="modern"] .gl-sw + .gl-sw { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .gl-sw--ack { font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-node__tools { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .gl-node__tools form { display: inline-flex; }

    {{-- The link form: grouped fields, the three tick boxes as switch rows --}}
    html[data-ui="modern"] [data-gpo-link-form] .space-y-1 { border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .1); overflow: hidden; align-self: start; }
    html[data-ui="modern"] [data-gpo-link-form] label.block { display: flex; align-items: center; justify-content: space-between; flex-direction: row-reverse; gap: 14px; padding: 12px 14px; margin: 0 !important; color: var(--lg-text-2); font-size: 13px; cursor: pointer; }
    html[data-ui="modern"] [data-gpo-link-form] label.block + label.block { border-top: 1px solid var(--lg-sep); }
    @media (max-width: 640px) { html[data-ui="modern"] .gl-map__root { border-radius: var(--lg-r-lg); } }
</style>
