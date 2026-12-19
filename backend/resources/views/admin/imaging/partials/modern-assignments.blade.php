{{--
    Modern view, Imaging > Group images: "The lab roster". One glass card per lab: the image it should run, a ring with how many PCs run it,
    the PCs as little name tags (the ones that are not up to date come first and carry a state mark), the automatic replacement window in words,
    and the same Re-image now / Remove forms. The "give a group its image" form is a sheet with the replacement schedule folded in.
    Reads the same $assignments, $groups, $images, $canDeploy as the classic page (which stays underneath, hidden by data-img-classic).
--}}
@php $mdDays = ['' => 'every day', 0 => 'Sunday', 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday']; @endphp
<div class="mu-only mx mx-roster" data-img-modern="assignments">
    <section class="mx-plate mu-lg" style="--i: 0">
        <span class="mi-dot" aria-hidden="true"></span>
        <div>Give a group (a lab) its image. The list shows which PCs run it (DMS writes a marker when it re-images a PC). With
            <strong>automatic replacement</strong>, DMS re-images a wave of the other PCs in a weekly or daily window, with the newest version that passed its pilot (or the version you pinned).</div>
    </section>

    @forelse ($assignments as $item)
        @php
            $a = $item['assignment'];
            $rows = collect($item['rows']);
            $ok = $rows->where('compliant', true)->count();
            $total = max(1, $rows->count());
            $sorted = $rows->sortBy(fn ($r) => $r['compliant'] ? 1 : 0)->values();
            $len = 2 * M_PI * 38;
        @endphp
        <article class="mx-lab mu-lg" style="--i: {{ $loop->index + 1 }}" data-imaging-lab="{{ $a->id }}">
            <div class="mx-lab__top">
                <div class="mx-lab__ring" @if ($ok === $rows->count() && $rows->count() > 0) data-all="1" @endif role="img" aria-label="{{ $ok }} of {{ $rows->count() }}">
                    <svg viewBox="0 0 90 90" aria-hidden="true"><circle cx="45" cy="45" r="38"/><circle cx="45" cy="45" r="38" style="--len: {{ round($len, 1) }}; --off: {{ round($len * (1 - $ok / $total), 1) }}"/></svg>
                    <b>{{ $ok }}<small>/{{ $rows->count() }}</small></b>
                </div>
                <div class="mx-lab__title">
                    <h2 translate="no">{{ $a->group?->name ?? 'deleted group' }}</h2>
                    <p><span class="mx-lab__arrow" aria-hidden="true">&rarr;</span> <strong translate="no">{{ $a->image?->name ?? 'deleted image' }}</strong>
                        <span class="mi-chip">{{ $item['target'] ? 'v'.$item['target']->version : 'no approved version that passed its pilot' }}</span></p>
                    <p class="mx-lab__auto">
                        @if ($a->auto_replace)
                            <span class="mi-dot mi-dot--ok" aria-hidden="true"></span> <span>Automatic replacement</span> <span>{{ $mdDays[$a->replace_weekday ?? ''] }}</span> <span>at {{ $a->replace_time }}, {{ $a->wave_size }} PC(s) per window.</span>
                        @else
                            <span class="mi-dot" aria-hidden="true"></span> Automatic replacement off
                        @endif
                    </p>
                </div>
                @if ($canDeploy)
                    <div class="mx-dock">
                        @if ($item['target'])<a class="mi-btn mi-btn--primary mi-btn--sm" href="{{ route('admin.imaging.deploy', $item['target']) }}">Re-image now…</a>@endif
                        <form method="POST" action="{{ route('admin.imaging.assignments.destroy', $a) }}" onsubmit="return confirm('Remove this group image? No computer is changed.')">@csrf<button type="submit" class="mi-btn mi-btn--danger mi-btn--sm">Remove</button></form>
                    </div>
                @endif
            </div>
            <ul class="mx-legend">
                @foreach ([['compliant', 'up to date', 'mi-dot--ok'], ['progress', 'being re-imaged', 'mi-dot--live'], ['different', 'different image', 'mi-dot--warn'], ['blocked', 'cannot be re-imaged', 'mi-dot--warn']] as [$lk, $ll, $ld])
                    @php $ln = $rows->filter(fn ($r) => match ($lk) { 'compliant' => $r['compliant'], 'progress' => ! $r['compliant'] && $r['in_progress'], 'blocked' => ! $r['compliant'] && ! $r['in_progress'] && $r['blocker'], default => ! $r['compliant'] && ! $r['in_progress'] && ! $r['blocker'] })->count(); @endphp
                    @if ($ln > 0)<li><span class="mi-dot {{ $ld }}" aria-hidden="true"></span><b>{{ $ln }}</b> <span>{{ $ll }}</span></li>@endif
                @endforeach
            </ul>
            <div class="mx-tags" data-imaging-compliance-modern="{{ $a->id }}">
                @foreach ($sorted as $r)
                    <span class="mx-tag-pc @if ($loop->index >= 60) mx-tag-pc--rest @endif" data-compliant="{{ $r['compliant'] ? '1' : '0' }}" @if ($r['blocker']) title="{{ $r['blocker'] }}" @endif>
                        <span class="mi-dot {{ $r['compliant'] ? 'mi-dot--ok' : ($r['in_progress'] ? 'mi-dot--live' : 'mi-dot--warn') }}" aria-hidden="true"></span>
                        <span translate="no">{{ $r['device']->hostname }}</span>
                                            </span>
                @endforeach
                @if ($sorted->isEmpty())<p class="mx-note">No computers in this group.</p>@endif
            </div>
            @if ($sorted->count() > 60)
                <button type="button" class="mi-btn mi-btn--sm mx-more" data-mx-more aria-expanded="false">Show all computers</button>
            @endif
            @foreach ($sorted->filter(fn ($r) => ! $r['compliant'] && ! $r['in_progress'] && $r['blocker'])->take(3) as $r)
                <p class="mx-lab__why"><span translate="no">{{ $r['device']->hostname }}</span>: {{ $r['blocker'] }}</p>
            @endforeach
        </article>
    @empty
        <section class="mi-empty mu-lg" style="--i: 1">
            <span class="mx-disc mx-disc--off mx-disc--spin" aria-hidden="true" style="margin: 0 auto"></span>
            <h3>No group image yet</h3>
            <p>Give a group its image below.</p>
        </section>
    @endforelse

    @if ($canDeploy)
        <details class="mx-sheet mu-lg" style="--i: 5" @if (count($assignments) === 0 || $errors->any()) open @endif>
            <summary><span class="mx-sheet__head"><span><span class="mx-sheet__title">Give a group its image</span><span class="mx-sheet__sub" style="display:block">Saving again for the same group replaces its settings.</span></span></span></summary>
            <form method="POST" action="{{ route('admin.imaging.assignments.store') }}" class="mx-form" data-imaging-assign-modern>@csrf
                <label class="mx-f"><span class="mx-lbl">Group</span><select class="mx-in" name="group_id" required>@foreach ($groups as $g)<option value="{{ $g->id }}" translate="no">{{ $g->name }}</option>@endforeach</select></label>
                <label class="mx-f"><span class="mx-lbl">Image</span><select class="mx-in" name="golden_image_id" required @disabled($images->isEmpty())>@foreach ($images as $i)<option value="{{ $i->id }}" translate="no">{{ $i->name }}</option>@endforeach</select>@if ($images->isEmpty())<span class="mx-help" data-no-images-modern><span>Create an image first.</span> <a href="{{ route('admin.imaging.index') }}">Open the image library</a></span>@endif</label>
                <label class="mx-f"><span class="mx-lbl">Version</span><select class="mx-in" name="pinned_version_id"><option value="">newest version that passed its pilot</option>@foreach ($images as $i)@foreach ($i->versions->where('status', 'approved') as $v)<option value="{{ $v->id }}">{{ $i->name }} v{{ $v->version }} (pinned)</option>@endforeach @endforeach</select></label>
                <label class="mx-check mx-wide"><input type="checkbox" name="auto_replace" value="1" data-mx-auto><span><b>Replace other PCs automatically</b></span></label>
                <label class="mx-f"><span class="mx-lbl">On</span><select class="mx-in" name="replace_weekday">@foreach ($mdDays as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
                <label class="mx-f"><span class="mx-lbl">At (start of the window, 1 hour)</span><input type="time" class="mx-in" name="replace_time" value="22:00"></label>
                <label class="mx-f"><span class="mx-lbl">PCs per window</span><input type="number" min="1" max="100" class="mx-in" name="wave_size" value="10"></label>
                <div class="mx-wide mx-dock"><button type="submit" class="mi-btn mi-btn--primary" @disabled($images->isEmpty())>Save group image</button></div>
            </form>
        </details>
    @endif
</div>

@once
<style>
    html[data-ui="modern"] .mx-lab { display: grid; gap: 16px; padding: 20px 22px; border-radius: var(--lg-r-xl); animation: mx-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 70ms + .1s); }
    html[data-ui="modern"] .mx-lab__top { display: flex; align-items: center; gap: 20px; flex-wrap: wrap; }
    html[data-ui="modern"] .mx-lab__title { flex: 1; min-width: 200px; }
    html[data-ui="modern"] .mx-lab__title h2 { margin: 0; font: 700 24px/1.15 var(--lg-font); letter-spacing: -.025em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mx-lab__title p { margin: 6px 0 0; font: 400 14px/1.5 var(--lg-font); color: var(--lg-text-2); display: flex; flex-wrap: wrap; gap: 4px 8px; align-items: center; }
    html[data-ui="modern"] .mx-lab__title strong { color: var(--lg-text); }
    html[data-ui="modern"] .mx-lab__auto { font-size: 12.5px !important; }
    html[data-ui="modern"] .mx-lab__ring { position: relative; flex: none; width: 84px; height: 84px; }
    html[data-ui="modern"] .mx-lab__ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
    html[data-ui="modern"] .mx-lab__ring circle { fill: none; stroke-width: 7; stroke-linecap: round; }
    html[data-ui="modern"] .mx-lab__ring circle:first-child { stroke: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mx-lab__ring circle:last-child { stroke: #f4f4f5; stroke-dasharray: var(--len); stroke-dashoffset: var(--off); animation: mx-ring 1.1s .3s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mx-lab__ring[data-all="1"] circle:last-child { stroke: var(--lg-ok, #34d399); }
    html[data-ui="modern"] .mx-lab__ring b { position: absolute; inset: 0; display: grid; place-items: center; font: 700 22px/1 var(--lg-font); letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mx-lab__ring small { font-size: 12px; font-weight: 500; color: var(--lg-text-2); }
    @keyframes mx-ring { from { stroke-dashoffset: var(--len); } }
    html[data-ui="modern"] .mx-tags { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mx-tag-pc { display: inline-flex; align-items: center; gap: 8px; padding: 7px 13px 7px 11px; border-radius: 999px; background: rgba(255, 255, 255, .08); font: 600 13px/1 var(--lg-font); max-width: 100%; }
    html[data-ui="modern"] .mx-legend { list-style: none; margin: 0; padding: 0; display: flex; gap: 8px 20px; flex-wrap: wrap; font: 400 13px/1 var(--lg-font); color: var(--lg-text-2); }
    html[data-ui="modern"] .mx-legend li { display: inline-flex; align-items: center; gap: 7px; }
    html[data-ui="modern"] .mx-legend b { color: var(--lg-text); }
    html[data-ui="modern"] .mx-tag-pc--rest { display: none; }
    html[data-ui="modern"] .mx-tags[data-open="1"] .mx-tag-pc--rest { display: inline-flex; }
    html[data-ui="modern"] .mx-more { justify-self: start; }
    html[data-ui="modern"] .mx-lab__why { margin: 0; font: 400 12.5px/1.45 var(--lg-font); color: var(--lg-text-2); }
    @media (max-width: 560px) { html[data-ui="modern"] .mx-lab { padding: 16px; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mx-lab, html[data-ui="modern"] .mx-lab__ring circle { animation: none !important; } }
</style>
<script>
document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-mx-more]');
    if (!b) return;
    var tags = b.previousElementSibling;
    var open = tags.getAttribute('data-open') === '1';
    tags.setAttribute('data-open', open ? '0' : '1');
    b.setAttribute('aria-expanded', open ? 'false' : 'true');
});
</script>
@endonce
