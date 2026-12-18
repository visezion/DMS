{{--
    Modern view, Imaging > Re-image computers: "The departure gate". A rail of three stages (choose, review, confirm). The plate says what is replaced,
    stage 1 picks a group and/or single PCs (a search box narrows the list; it has no name, so it is never sent), stage 2 lists every PC with a ready or
    skipped mark, stage 3 asks for the reason and the word REIMAGE. Same routes, field names and validation as the classic page (hidden by data-img-classic).
    Expects $version, $blocker, $groups, $devices and $review (null until the PCs were checked).
--}}
@php
    $mdOk = $review ? $review->filter(fn ($r) => $r['blocker'] === null) : collect();
    $mdCanConfirm = $review && $mdOk->isNotEmpty() && ! $blocker;
@endphp
<div class="mu-only mx" data-img-modern="deploy">
    <section class="mx-plate mx-plate--warn mu-lg" style="--i: 0" data-deploy-plate>
        <span class="mi-dot mi-dot--warn mi-dot--pulse" aria-hidden="true"></span>
        <div>
            <strong translate="no">{{ $version->image->name }} v{{ $version->version }}</strong> (<span translate="no">{{ $version->wim_image_name }}</span>, build <span translate="no">{{ $version->os_build ?? '?' }}</span>).
            Each PC downloads the image, restarts into WinPE and comes back with this Windows: <strong>everything on its drive C: is replaced</strong>.
            It keeps its name, DMS record and groups, rejoins the domain by itself and re-installs the DMS agent and protection engine.
            Data on other drives is not touched. BitLocker must be off.
        </div>
    </section>
    @if ($blocker)
        <section class="mx-plate mx-plate--bad mu-lg" style="--i: 1" data-imaging-version-blocker><span class="mi-dot mi-dot--bad" aria-hidden="true"></span><div>{{ $blocker }}</div></section>
    @endif

    <ol class="mx-rail" style="--i: 2">
        {{-- Stage 1 --}}
        <li class="mx-stage" data-state="{{ $review ? 'done' : 'current' }}">
            <span class="mx-stage__node" aria-hidden="true">{{ $review ? '✓' : '1' }}</span>
            <section class="mx-sheet mu-lg">
                <div class="mx-sheet__head"><div><h2 class="mx-sheet__title">Choose the computers</h2><p class="mx-sheet__sub">A whole group, single computers, or both.</p></div></div>
                <form method="POST" action="{{ route('admin.imaging.deploy.review', $version) }}" class="mx-form mx-form--2" data-imaging-choose-modern>@csrf
                    <label class="mx-f" for="m-d-group"><span class="mx-lbl">A whole group</span>
                        <select id="m-d-group" class="mx-in" name="group_id"><option value="">none</option>@foreach ($groups as $g)<option value="{{ $g->id }}" translate="no">{{ $g->name }}</option>@endforeach</select></label>
                    <div class="mx-f">
                        <label class="mx-lbl" for="m-d-devices">And/or single computers (Ctrl+click for several)</label>
                        <input type="search" class="mx-in mx-find" placeholder="Find a computer" aria-label="Find a computer" autocomplete="off" data-deploy-find>
                        <select id="m-d-devices" class="mx-in mx-pick" name="device_ids[]" multiple size="8" data-deploy-devices>@foreach ($devices as $d)<option value="{{ $d->id }}" translate="no">{{ $d->hostname }} ({{ __('imaging.agent_label') }} {{ $d->agent_version ?: '?' }})</option>@endforeach</select>
                    </div>
                    <div class="mx-wide mx-dock"><button type="submit" class="mi-btn mi-btn--primary">Check these computers</button></div>
                </form>
            </section>
        </li>

        {{-- Stage 2 --}}
        @if ($review)
            <li class="mx-stage" data-state="{{ $mdCanConfirm ? 'done' : 'current' }}">
                <span class="mx-stage__node" aria-hidden="true">{{ $mdCanConfirm ? '✓' : '2' }}</span>
                <section class="mx-sheet mu-lg">
                    <div class="mx-sheet__head"><div><h2 class="mx-sheet__title">Review</h2><p class="mx-sheet__sub">{{ $mdOk->count().' of '.$review->count().' computer(s) can be re-imaged.' }}</p></div></div>
                    <ul class="mx-inset" data-imaging-review-modern>
                        @foreach ($review as $r)
                            <li class="mx-inset__row" data-review-device="{{ $r['device']->id }}" data-ok="{{ $r['blocker'] === null ? '1' : '0' }}">
                                <span class="mi-dot {{ $r['blocker'] === null ? 'mi-dot--ok' : 'mi-dot--bad' }}" aria-hidden="true"></span>
                                <div class="mx-li__text">
                                    <strong class="mx-li__title" translate="no">{{ $r['device']->hostname }}</strong>
                                    @if ($r['blocker'] !== null)<span class="mx-li__sub mx-bad">{{ $r['blocker'] }}</span>@endif
                                </div>
                                <span class="mi-chip">{{ $r['blocker'] === null ? 'ready' : 'skipped' }}</span>
                                <span class="mx-li__end">@if ($r['pack'])<span translate="no">{{ $r['pack']->label }}</span>@else none (Windows drivers only) @endif</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            </li>

            @if ($mdCanConfirm)
                <li class="mx-stage" data-state="current">
                    <span class="mx-stage__node" aria-hidden="true">3</span>
                    <section class="mx-sheet mx-sheet--final mu-lg">
                        <div class="mx-sheet__head"><div><h2 class="mx-sheet__title">Confirm</h2></div></div>
                        <form method="POST" action="{{ route('admin.imaging.deploy.store', $version) }}" class="mx-form mx-form--2" data-imaging-confirm-modern>@csrf
                            @foreach ($mdOk as $r)<input type="hidden" name="device_ids[]" value="{{ $r['device']->id }}">@endforeach
                            <label class="mx-f" for="m-c-reason"><span class="mx-lbl">Reason (kept in the audit log)</span>
                                <input id="m-c-reason" class="mx-in" name="reason" required minlength="5" maxlength="500" value="{{ old('reason') }}" placeholder="New term image for lab 2"></label>
                            <label class="mx-f" for="m-c-when"><span class="mx-lbl">Start (optional)</span>
                                <input id="m-c-when" type="datetime-local" class="mx-in" name="scheduled_at" value="{{ old('scheduled_at') }}">
                                <span class="mx-help">Empty: as soon as the image is downloaded. A time (server time, {{ config('app.timezone') }}): the image is downloaded now and the PC is re-imaged then.</span></label>
                            <label class="mx-check"><input type="checkbox" name="pilot" value="1" @checked(old('pilot', ! $version->pilotPassed()))><span>Pilot: these computers count toward the {{ $version->pilot_required }} pilot computer(s) of this version ({{ $version->pilot_succeeded }} done). {{ $version->pilotPassed() ? '' : 'Required until the pilot passed.' }}</span></label>
                            <label class="mx-check"><input type="checkbox" name="reinstall_engine" value="1" checked><span>Install the DMS protection engine again afterwards (needed to re-image them again).</span></label>
                            <label class="mx-f mx-wide" for="m-c-confirm"><span class="mx-lbl">Type REIMAGE to confirm</span>
                                <input id="m-c-confirm" class="mx-in mx-in--confirm" name="confirm" required autocomplete="off" placeholder="REIMAGE"></label>
                            <div class="mx-wide mx-dock"><button type="submit" class="mi-btn mi-btn--primary mi-btn--danger">Re-image {{ $mdOk->count() }} computer(s)</button></div>
                        </form>
                    </section>
                </li>
            @endif
        @endif
    </ol>
</div>
<script>
(function () {
    var find = document.querySelector('[data-deploy-find]'), sel = document.querySelector('[data-deploy-devices]');
    if (!find || !sel) return;
    find.addEventListener('input', function () {
        var q = find.value.trim().toLowerCase();
        Array.prototype.forEach.call(sel.options, function (o) { o.hidden = q !== '' && o.text.toLowerCase().indexOf(q) < 0; });
    });
})();
</script>
@once
<style>
html[data-ui="modern"] .mx-rail { list-style: none; margin: 0; padding: 0; display: grid; gap: 14px; position: relative; }
html[data-ui="modern"] .mx-stage { position: relative; padding-left: 58px; min-width: 0; }
html[data-ui="modern"] .mx-stage::before { content: ""; position: absolute; left: 19px; top: 40px; bottom: -16px; width: 2px; background: rgba(255, 255, 255, .22); transform-origin: top; animation: mx-drop .7s .3s var(--lg-spring) backwards; }
html[data-ui="modern"] .mx-stage:last-child::before { display: none; }
html[data-ui="modern"] .mx-stage__node { position: absolute; left: 0; top: 14px; width: 40px; height: 40px; border-radius: 50%; display: grid; place-items: center; font: 700 16px/1 var(--lg-font); background: rgba(255, 255, 255, .12); border: 1px solid var(--lg-border); color: var(--lg-text); }
html[data-ui="modern"] .mx-stage[data-state="current"] .mx-stage__node { background: #f5f5f7; color: #0b0b0f; border-color: transparent; box-shadow: 0 0 0 5px rgba(255, 255, 255, .14); }
html[data-ui="modern"] .mx-stage[data-state="done"] .mx-stage__node { background: var(--lg-ok, #34d399); color: #0b0b0f; border-color: transparent; }
html[data-ui="modern"] .mx-find { margin-bottom: 8px; }
html[data-ui="modern"] .mx-pick { min-height: 190px; }
html[data-ui="modern"] .mx-inset { list-style: none; margin: 0; padding: 0; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); overflow: hidden; }
html[data-ui="modern"] .mx-inset__row { display: flex; align-items: center; gap: 12px; padding: 12px 16px; flex-wrap: wrap; }
html[data-ui="modern"] .mx-inset__row + .mx-inset__row { box-shadow: 0 -1px 0 var(--lg-sep); }
html[data-ui="modern"] .mx-inset__row .mx-li__text { flex: 1 1 160px; min-width: 0; }
html[data-ui="modern"] .mx-inset__row .mx-li__end { max-width: 220px; text-align: right; }
html[data-ui="modern"] .mx-bad { color: var(--lg-bad, #fb7185); }
html[data-ui="modern"] .mx-sheet--final { box-shadow: inset 0 0 0 1.5px rgba(251, 113, 133, .45); }
html[data-ui="modern"] .mx-sheet--final .mx-dock .mi-btn--danger { background: #f5f5f7; color: #0b0b0f; }
@media (max-width: 560px) {
    html[data-ui="modern"] .mx-stage { padding-left: 0; }
    html[data-ui="modern"] .mx-stage__node { position: static; margin-bottom: 8px; width: 34px; height: 34px; }
    html[data-ui="modern"] .mx-stage::before { display: none; }
    html[data-ui="modern"] .mx-inset__row .mx-li__end { max-width: none; text-align: left; flex-basis: 100%; }
}
@media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mx-stage::before { animation: none !important; } }
</style>
@endonce
