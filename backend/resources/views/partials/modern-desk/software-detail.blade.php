{{--
    Modern view, one package as an app page: a hero (the squircle icon, name, state and the four numbers as a strip) and a sticky
    rollout dock (Install on PCs, Add a version, Install history, Delete package). Included at the top of admin/package-detail.blade.php,
    so it reads that view's data ($package, $versions, $latestVersion, $runTotals, $filesByVersion, $typeLabel ...).
    The classic page stays underneath and does the work: the dock buttons open its Install on PCs form, jump to its sections and
    press its own Delete form (same confirmation). Every classic block this replaces is hidden in the modern view only.
--}}
@php
    $swName = trim((string) $package->name);
    $swWords = preg_split('/[\s\-_.]+/u', $swName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $swInitials = mb_strtoupper(count($swWords) > 1 ? mb_substr($swWords[0], 0, 1).mb_substr($swWords[1], 0, 1) : mb_substr($swName !== '' ? $swName : '?', 0, 2));
    $swTypeIcon = ['winget' => 'globe', 'msi' => 'package', 'exe' => 'app-window', 'custom' => 'app-window', 'config_file' => 'file-text', 'archive_bundle' => 'folder-open'][$type] ?? 'package';
    $swState = $versions->count() === 0 ? 'none' : ($runTotals['failed'] > 0 ? 'warn' : 'ok');
    $swCanInstall = $latestVersion && ($type === 'winget' || isset($filesByVersion[$latestVersion->id]));
@endphp

<section class="mu-only mu-desk-swd" data-mu-desk="software-package" aria-label="{{ \App\Support\Admin\UiText::t('Package Detail') }}">
    <div class="swd-hero">
        <a class="swd-back" href="{{ route('admin.packages') }}"><x-icon name="arrow-left" :size="15" /> <span>Back to Packages</span></a>
        <div class="swd-id">
            <span class="swd-icon" aria-hidden="true"><span translate="no">{{ $swInitials }}</span><span class="swd-icon__kind"><x-icon name="{{ $swTypeIcon }}" :size="15" /></span></span>
            <div class="swd-id__text">
                <p class="swd-eyebrow"><span>{{ $typeLabel }}</span></p>
                <h2 translate="no">{{ $swName }}</h2>
                <p class="swd-pub">@if (filled($package->publisher))<span translate="no">{{ $package->publisher }}</span>@else<span>Unknown publisher</span>@endif <span class="swd-pub__dot" aria-hidden="true"></span> <code translate="no">{{ $package->slug }}</code></p>
                <p class="swd-state swd-state--{{ $swState }}" data-package-summary-modern>
                    <span class="swd-state__dot" aria-hidden="true"></span>
                    @if ($swState === 'none')<span>No version yet</span>@elseif ($swState === 'warn')<span>Some installs failed</span>@else<span>Ready to install</span>@endif
                </p>
            </div>
        </div>

        {{-- The four numbers as one strip with hairlines, like the facts row of an app page. --}}
        <dl class="swd-strip">
            <div><dt>Versions</dt><dd translate="no">{{ $versions->count() }}</dd></div>
            <div><dt>Newest</dt><dd translate="no">{{ $latestVersion ? \App\Support\Admin\PackageVersionLabel::format($latestVersion->version) : '-' }}</dd></div>
            <div><dt>Successful installs</dt><dd class="{{ $runTotals['success'] > 0 ? 'is-ok' : '' }}" translate="no">{{ $runTotals['success'] }}</dd></div>
            <div><dt>Failed installs</dt><dd class="{{ $runTotals['failed'] > 0 ? 'is-bad' : '' }}" translate="no">{{ $runTotals['failed'] }}</dd></div>
            <div><dt>Waiting</dt><dd class="{{ $runTotals['pending'] > 0 ? 'is-warn' : '' }}" translate="no">{{ $runTotals['pending'] }}</dd></div>
        </dl>
    </div>

    <nav class="swd-dock" aria-label="{{ \App\Support\Admin\UiText::t('Package actions') }}">
        @if ($swCanInstall)
            <button type="button" class="swd-btn swd-btn--primary" data-swd-install><x-icon name="download" :size="16" /> <span>Install on PCs</span></button>
        @endif
        <a class="swd-btn {{ $swCanInstall ? '' : 'swd-btn--primary' }}" href="#add-version"><x-icon name="plus" :size="16" /> <span>Add a version</span></a>
        <a class="swd-btn" href="#install-history"><x-icon name="history" :size="16" /> <span>Install history</span></a>
        <button type="button" class="swd-btn swd-btn--danger" data-swd-delete="{{ route('admin.packages.delete', $package->id) }}"><x-icon name="trash-2" :size="16" /> <span>Delete package</span></button>
    </nav>
</section>

<script>
    (function () {
        var root = document.querySelector('[data-mu-desk="software-package"]');
        if (!root || root.dataset.ready) return;
        root.dataset.ready = '1';
        {{-- Install on PCs: opens the newest version's own Install form (same fields, same Install now) and scrolls to it. --}}
        var install = root.querySelector('[data-swd-install]');
        if (install) install.addEventListener('click', function () {
            var details = document.querySelector('[data-version] details');
            if (!details) return;
            details.open = true;
            details.scrollIntoView({ block: 'center', behavior: 'smooth' });
            var first = details.querySelector('[data-target-search]');
            if (first) first.focus({ preventScroll: true });
        });
        {{-- Delete package: presses the page's own Delete form, so the same confirmation appears. --}}
        var del = root.querySelector('[data-swd-delete]');
        if (del) del.addEventListener('click', function () {
            var path = new URL(del.getAttribute('data-swd-delete'), window.location.href).pathname;
            var form = Array.prototype.find.call(document.querySelectorAll('.pkg-page form[method="POST"]'), function (f) { return new URL(f.action, window.location.href).pathname === path; });
            if (!form) return;
            if (form.requestSubmit) { form.requestSubmit(); } else if (!form.onsubmit || form.onsubmit() !== false) { form.submit(); }
        });
    })();
</script>

<style>
    {{-- What the hero replaces: the page header, the summary hero and the four counters. --}}
    html[data-ui="modern"] .pkg-page > .ds-page-header,
    html[data-ui="modern"] .pkg-page > [data-package-summary],
    html[data-ui="modern"] .pkg-page > .ds-stats { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-swd { display: contents !important; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .swd-hero { position: relative; isolation: isolate; display: grid; gap: 20px; padding: 22px 28px 24px; border-radius: var(--lg-r-xl); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: swd-rise .65s var(--lg-spring) backwards; }
    html[data-ui="modern"] .swd-hero::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    @keyframes swd-rise { from { opacity: 0; transform: translateY(16px) scale(.985); } }
    html[data-ui="modern"] .swd-back { justify-self: start; display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px 6px 10px; border-radius: 99px; font-size: 13px; font-weight: 600; color: var(--lg-text) !important; text-decoration: none; background: var(--lg-control); transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .swd-back:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .swd-back:active { transform: scale(.97); }
    html[data-ui="modern"] .swd-id { display: flex; align-items: center; gap: 26px; min-width: 0; }
    html[data-ui="modern"] .swd-icon { position: relative; flex: none; display: grid; place-items: center; width: 132px; height: 132px; border-radius: 30px; color: var(--lg-on-light); background: linear-gradient(160deg, #fff, #d4d4d8); box-shadow: 0 18px 38px rgba(0, 0, 0, .4), inset 0 1px 0 #fff; animation: swd-icon .8s var(--lg-spring) backwards .1s; }
    @keyframes swd-icon { from { opacity: 0; transform: scale(.7) rotate(-8deg); } }
    html[data-ui="modern"] .swd-icon > span:first-child { font-size: 3.1rem; font-weight: 800; letter-spacing: -.04em; }
    html[data-ui="modern"] .swd-icon__kind { position: absolute; right: -6px; bottom: -6px; display: grid !important; place-items: center; width: 34px; height: 34px; border-radius: 50%; color: var(--lg-text); background: rgba(24, 24, 28, .88); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .swd-id__text { display: grid; gap: 4px; min-width: 0; }
    html[data-ui="modern"] .swd-eyebrow { margin: 0; font-size: 12px; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; color: var(--lg-text-2); }
    html[data-ui="modern"] .swd-id h2 { margin: 0; font-size: clamp(2rem, 3.6vw, 3.2rem); font-weight: 800; letter-spacing: -.04em; line-height: 1.04; color: var(--lg-text); overflow-wrap: anywhere; }
    html[data-ui="modern"] .swd-pub { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .swd-pub code { padding: 1px 9px; border-radius: 99px; font-size: 12px; color: var(--lg-text-2); background: var(--lg-control); }
    html[data-ui="modern"] .swd-pub__dot { width: 3px; height: 3px; border-radius: 50%; background: currentColor; }
    html[data-ui="modern"] .swd-state { display: inline-flex; align-items: center; gap: 8px; justify-self: start; margin: 8px 0 0; padding: 5px 14px 5px 11px; border-radius: 99px; font-size: 13px; font-weight: 650; color: var(--lg-text); background: var(--lg-control); }
    html[data-ui="modern"] .swd-state__dot { width: 8px; height: 8px; border-radius: 50%; background: var(--lg-ok); box-shadow: 0 0 0 0 rgba(52, 211, 153, .5); animation: swd-pulse 2.4s ease-out infinite; }
    html[data-ui="modern"] .swd-state--warn .swd-state__dot { background: var(--lg-warn); box-shadow: 0 0 0 0 rgba(251, 191, 36, .5); }
    html[data-ui="modern"] .swd-state--none .swd-state__dot { background: var(--lg-warn); animation: none; }
    @keyframes swd-pulse { 70% { box-shadow: 0 0 0 9px rgba(52, 211, 153, 0); } 100% { box-shadow: 0 0 0 0 rgba(52, 211, 153, 0); } }

    html[data-ui="modern"] .swd-strip { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); margin: 0; padding: 12px 0; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .2); }
    html[data-ui="modern"] .swd-strip > div { display: grid; gap: 3px; min-width: 0; padding: 0 12px; text-align: center; }
    html[data-ui="modern"] .swd-strip > div + div { border-left: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .swd-strip dt { font-size: 10.5px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .swd-strip dd { margin: 0; font-size: 1.5rem; font-weight: 800; letter-spacing: -.02em; color: var(--lg-text); font-variant-numeric: tabular-nums; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .swd-strip dd.is-ok { color: var(--lg-ok); }
    html[data-ui="modern"] .swd-strip dd.is-bad { color: var(--lg-bad); }
    html[data-ui="modern"] .swd-strip dd.is-warn { color: var(--lg-warn); }

    {{-- The dock: one floating glass capsule that stays under the top of the window while the page scrolls. --}}
    html[data-ui="modern"] .swd-dock { position: sticky; top: 96px; z-index: 30; justify-self: center; display: flex; flex-wrap: wrap; justify-content: center; gap: 6px; max-width: 100%; padding: 6px; border-radius: 99px; background: var(--lg-fill), rgba(20, 20, 26, .94); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: swd-rise .65s var(--lg-spring) backwards .15s; }
    html[data-ui="modern"] .swd-btn { display: inline-flex; align-items: center; gap: 8px; padding: 9px 18px; border: 0; border-radius: 99px; font: inherit; font-size: 13.5px; font-weight: 600; cursor: pointer; color: var(--lg-text) !important; text-decoration: none; background: transparent; transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .swd-btn:hover { background: var(--lg-control); }
    html[data-ui="modern"] .swd-btn:active { transform: scale(.96); }
    html[data-ui="modern"] .swd-btn:focus-visible, html[data-ui="modern"] .swd-back:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .swd-btn--primary { background: var(--lg-control-on); color: var(--lg-on-light) !important; }
    html[data-ui="modern"] .swd-btn--primary:hover { background: #fff; }
    html[data-ui="modern"] .swd-btn--danger { color: var(--lg-bad) !important; }
    html[data-ui="modern"] .swd-btn--danger:hover { background: rgba(251, 113, 133, .16); }

    @media (max-width: 760px) {
        html[data-ui="modern"] .swd-hero { padding: 18px 16px 18px; }
        html[data-ui="modern"] .swd-id { flex-direction: column; align-items: flex-start; gap: 16px; }
        html[data-ui="modern"] .swd-icon { width: 96px; height: 96px; border-radius: 23px; }
        html[data-ui="modern"] .swd-icon > span:first-child { font-size: 2.2rem; }
        html[data-ui="modern"] .swd-strip { grid-template-columns: repeat(3, minmax(0, 1fr)); row-gap: 12px; }
        html[data-ui="modern"] .swd-strip > div:nth-child(4) { border-left: 0; }
        html[data-ui="modern"] .swd-strip dd { font-size: 1.2rem; white-space: normal; overflow-wrap: anywhere; }
        html[data-ui="modern"] .swd-dock { border-radius: 26px; width: 100%; }
        html[data-ui="modern"] .swd-btn { flex: 1 1 calc(50% - 6px); justify-content: center; padding: 9px 10px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-swd *, html[data-ui="modern"] .swd-hero, html[data-ui="modern"] .swd-dock { animation: none !important; transition: none !important; }
    }
</style>
