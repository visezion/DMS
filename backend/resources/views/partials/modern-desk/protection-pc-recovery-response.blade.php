{{--
    Modern view, Workstation Protection > Recovery response: the "Safe display". The classic panel (shown once, hide button, two-minute
    auto-hide, the code in #recovery-code) stays; this adds the hero and re-skins the panel as glass with big keys.
    Uses the page's $device and $status.
--}}
@include('partials.modern-desk.protection-pc-base')

<section class="mu-only mu-pd mu-pd-response" data-mu-pd="recovery-response" aria-label="Recovery response">
    <div class="mu-pd-hero mu-lg">
        <div class="mu-pd-row" style="margin-bottom: 18px">
            <a href="{{ route('admin.protection.recovery') }}" class="mu-pd-btn"><x-icon name="arrow-left" :size="16" /> Recovery Management</a>
            <a href="{{ route('admin.protection.devices.show', ['deviceId' => $device->id]) }}" class="mu-pd-btn" translate="no">{{ $device->hostname }}</a>
        </div>
        <p class="mu-pd-eyebrow">Answer to a recovery challenge</p>
        <h1 class="mu-pd-title">Recovery response</h1>
        <p class="mu-pd-sub">The answer to a recovery challenge for one device. Read it out to the person at the PC.</p>
    </div>
</section>

<style>
    html[data-ui="modern"] .protection-shell:has(.mu-pd-response) [data-recovery-code-panel] { padding: 26px !important; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-response) [data-recovery-code-panel] > :first-child { color: var(--lg-warn) !important; font-size: 15px; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-response) [data-recovery-code-panel] .text-center { border-radius: var(--lg-r-lg); padding: 26px 18px !important; background: rgba(0, 0, 0, .38) !important; border: 1px solid var(--lg-border) !important; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .22), 0 0 40px rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-response) [data-recovery-code] { color: #fff !important; text-shadow: 0 0 22px rgba(255, 255, 255, .45); font-weight: 700; word-break: keep-all; animation: pr-code-in .9s var(--lg-spring) backwards .2s; }
    @keyframes pr-code-in { from { opacity: 0; letter-spacing: .6em; filter: blur(8px); } to { opacity: 1; filter: none; } }
</style>
