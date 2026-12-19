{{--
    Modern view, one Group Policy object: "The object sheet" header. A state strip (computer part and user part as two switch-like lamps, the
    version pair, the links count and the built-in mark) and the six sections of the object as a segmented control that keeps the classic ?tab=
    links. The section content below is the page's own forms (settings, links, status and name, filtering, history, PCs), restyled in glass by the
    shared kit and the rules at the end of this file. Reads $gpo, $links, $reports, $tab, $tabs. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
<section class="mu-only gl-app gl-obj" data-mu-desk="gpo-show" aria-label="Group Policy object">
    @if ($gpo)
        <div class="gl-obj__strip mu-lg gl-rise" style="--i: 1" data-gl-hero>
            <div class="gl-lamp" data-on="{{ $gpo->computerEnabled() ? 1 : 0 }}"><span class="gl-lamp__sw" aria-hidden="true"></span><x-icon name="monitor" :size="17" /><div><small>Computer part</small><strong>{{ $gpo->computerEnabled() ? 'On' : 'Off' }}</strong></div></div>
            <div class="gl-lamp" data-on="{{ $gpo->userEnabled() ? 1 : 0 }}"><span class="gl-lamp__sw" aria-hidden="true"></span><x-icon name="user" :size="17" /><div><small>User part</small><strong>{{ $gpo->userEnabled() ? 'On' : 'Off' }}</strong></div></div>
            <div class="gl-obj__fact"><small>Version (computer / user)</small><strong translate="no">{{ $gpo->computerVersion() }} / {{ $gpo->userVersion() }}</strong></div>
            <div class="gl-obj__fact"><small>Linked to</small><strong>{{ count($links) }} container(s)</strong></div>
            @if ($gpo->isProtected())<span class="gl-pill gl-pill--plain">Built in</span>@endif
        </div>
    @endif
    <nav class="gl-seg gl-obj__tabs gl-rise" style="--i: 2" aria-label="GPO sections">
        @foreach ($tabs as $t)
            <a href="{{ $t['url'] }}" @if ($t['active']) aria-current="page" @endif>{{ $t['label'] }}</a>
        @endforeach
    </nav>
</section>

<style>
    html[data-ui="modern"] .gl-obj .gl-obj__strip { display: flex; flex-wrap: wrap; align-items: center; gap: 14px 30px; padding: 16px 24px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .gl-obj .gl-lamp { display: flex; align-items: center; gap: 11px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-obj .gl-lamp__sw { position: relative; width: 42px; height: 26px; border-radius: 99px; background: rgba(255, 255, 255, .16); box-shadow: inset 0 1px 3px rgba(0, 0, 0, .35); flex: none; transition: background .35s var(--lg-spring); }
    html[data-ui="modern"] .gl-obj .gl-lamp__sw::after { content: ""; position: absolute; top: 2px; left: 2px; width: 22px; height: 22px; border-radius: 50%; background: #f5f5f7; box-shadow: 0 2px 5px rgba(0, 0, 0, .35); transition: transform .45s var(--lg-spring); }
    html[data-ui="modern"] .gl-obj .gl-lamp[data-on="1"] .gl-lamp__sw { background: var(--lg-ok); }
    html[data-ui="modern"] .gl-obj .gl-lamp[data-on="1"] .gl-lamp__sw::after { transform: translateX(16px); }
    html[data-ui="modern"] .gl-obj .gl-lamp div, html[data-ui="modern"] .gl-obj .gl-obj__fact { display: grid; gap: 0; }
    html[data-ui="modern"] .gl-obj small { font-size: 11px; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-obj strong { color: #fff; font-size: 15px; font-weight: 650; }
    html[data-ui="modern"] .gl-obj .gl-obj__tabs { justify-self: start; }

    @media (max-width: 640px) {
        html[data-ui="modern"] .gl-obj .gl-obj__strip { padding: 14px 16px; gap: 12px 20px; }
    }
</style>
