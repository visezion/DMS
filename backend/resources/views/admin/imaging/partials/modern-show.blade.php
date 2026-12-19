{{--
    Modern view, Imaging > one image: "The disc label". A big disc and the name of the image on a glass label, then the versions as a vertical timeline
    (newest on top, a rail with a node per version lit by its state), each version a glass card with its pilot meter and its actions, and the work
    forms (add a version, capture a reference PC, image settings) as folding sheets. The classic versions card and the three classic forms stay
    underneath inside [data-img-classic]; the uploaders stay visible. Same routes, field names and confirmations as the classic page.
    Expects $image, $versions, $canManage, $canDeploy, $canCapture, $readyFiles, $devices, $sealProfiles, $wimlib, $pendingFiles, $bytes, $signer.
--}}
@php
    $mdApproved = $versions->firstWhere('status', 'approved');
    $mdMark = ['draft' => 'warn', 'approved' => 'ok', 'retired' => ''];
    $mdWord = ['draft' => 'draft', 'approved' => 'approved', 'retired' => 'retired'];
    $mdSource = ['inspected' => 'read from the image', 'capture' => 'captured by DMS', 'attested' => 'confirmed by an admin'];
@endphp
<div class="mu-only mx mx-show" data-img-modern="show">
    <section class="mx-label mu-lg" style="--i: 0" aria-label="Image">
        <span class="mx-disc mx-disc--lg @if (! $mdApproved) mx-disc--off @endif" aria-hidden="true"></span>
        <div class="mx-label__text">
            <p class="mx-label__eyebrow">{{ $image->architecture }} <span>image</span></p>
            <h2 class="mx-label__name" translate="no">{{ $image->name }}</h2>
            @if ($image->description)<p class="mx-label__desc" translate="no">{{ $image->description }}</p>@endif
            <p class="mx-label__stats">
                <span><b>{{ $versions->count() }}</b> <span>Versions</span></span>
                <span><b>{{ $versions->where('status', 'approved')->count() }}</b> <span>approved</span></span>
                @if ($mdApproved)<span><b>v{{ $mdApproved->version }}</b> <span>can be deployed</span></span>@endif
            </p>
        </div>
        @if ($canManage && $canDeploy && $mdApproved)
            <div class="mx-dock"><a class="mi-btn mi-btn--primary" href="{{ route('admin.imaging.deploy', $mdApproved) }}">Deploy…</a></div>
        @endif
    </section>

    <p class="mx-note" style="--i: 1">{{ $image->architecture }} image. Only an approved version can be deployed; a new version must pass its pilot computers before every computer may get it.</p>

    @if ($versions->isEmpty())
        <section class="mi-empty mu-lg" style="--i: 1">
            <span class="mx-disc mx-disc--off mx-disc--spin" aria-hidden="true" style="margin: 0 auto"></span>
            <h3>No versions yet</h3>
            <p>Upload a WIM file below (or register one copied to the server), then add it as a version.</p>
        </section>
    @else
        <ol class="mx-tl" data-imaging-versions-modern aria-label="Versions">
            @foreach ($versions as $v)
                @php
                    $blocker = $v->fleetBlocker();
                    $mark = $mdMark[$v->status] ?? '';
                    $pilotMax = max(1, (int) $v->pilot_required);
                    $pilotPct = $v->pilot_required > 0 ? min(100, (int) round($v->pilot_succeeded / $pilotMax * 100)) : 100;
                @endphp
                <li class="mx-tl__item" style="--i: {{ $loop->index }}" data-imaging-version-card="{{ $v->id }}" data-status="{{ $v->status }}">
                    <span class="mx-tl__node" aria-hidden="true"><span class="mi-dot {{ $mark !== '' ? 'mi-dot--'.$mark : '' }}"></span></span>
                    <article class="mx-ver mu-lg">
                        <div class="mx-ver__top">
                            <div>
                                <h3 class="mx-ver__num">v{{ $v->version }}</h3>
                                <p class="mx-ver__what"><span translate="no">{{ $v->wim_image_name }}</span> <span class="mx-ver__dim"><span translate="no">{{ $v->edition_id }}</span> &middot; <span>build</span> {{ $v->os_build ?? '?' }} &middot; <span>index</span> {{ $v->wim_index }}</span></p>
                            </div>
                            <div class="mx-ver__state">
                                <span class="mi-chip"><span class="mi-dot {{ $mark !== '' ? 'mi-dot--'.$mark : '' }}" aria-hidden="true"></span>{{ $mdWord[$v->status] ?? $v->status }}</span>
                                @if ($v->approved_at)<span class="mx-ver__dim"><span>approved</span> {{ $v->approved_at->format('Y-m-d') }}</span>@endif
                            </div>
                        </div>
                        @if ($v->notes)<p class="mx-ver__notes" translate="no">{{ $v->notes }}</p>@endif

                        <dl class="mx-facts mx-ver__facts">
                            <div><dt>Size</dt><dd>{{ $bytes($v->file?->expected_bytes) ?: '—' }}@if ($v->expanded_bytes) <span class="mx-ver__dim">({{ $bytes($v->expanded_bytes) }} <span>applied</span>)</span>@endif</dd></div>
                            <div><dt>Generalized</dt><dd>
                                @if ($v->generalized === 'yes')<span class="mx-tag mx-tag--ok">yes</span>@elseif ($v->generalized === 'no')<span class="mx-tag mx-tag--bad">no</span>@else<span class="mx-tag mx-tag--warn">unknown</span>@endif
                                @if (isset($mdSource[$v->generalized_source]))<span class="mx-ver__dim">{{ $mdSource[$v->generalized_source] }}</span>@endif
                            </dd></div>
                            <div><dt>Boot signer</dt><dd>{{ $signer[$v->boot_signer] ?? $v->boot_signer }}</dd></div>
                        </dl>
                        @if ($v->contains_agent && $v->agent_sealed)<p class="mx-ver__agent mx-ver__agent--ok">sealed DMS agent inside (each PC enrols on its own)</p>@elseif ($v->contains_agent)<p class="mx-ver__agent mx-ver__agent--bad">enrolled DMS agent inside</p>@endif

                        <div>
                            <div class="mx-meter-label"><span>Pilot</span><b>{{ $v->pilot_succeeded }} / {{ $v->pilot_required }}</b></div>
                            <div class="mx-meter" @if ($v->pilot_required <= $v->pilot_succeeded) data-ok="1" @endif role="progressbar" aria-label="Pilot" aria-valuemin="0" aria-valuemax="{{ $v->pilot_required }}" aria-valuenow="{{ min($v->pilot_succeeded, $v->pilot_required) }}"><i style="--p: {{ $pilotPct }}%"></i></div>
                        </div>

                        @if ($canManage)
                            <div class="mx-dock mx-ver__dock">
                                @if ($v->status === 'approved' && $canDeploy)
                                    <a class="mi-btn mi-btn--primary mi-btn--sm" href="{{ route('admin.imaging.deploy', $v) }}">Deploy…</a>
                                @endif
                                @if ($v->status !== 'approved')
                                    <form method="POST" action="{{ route('admin.imaging.versions.approve', $v) }}">@csrf<button type="submit" class="mi-btn mi-btn--primary mi-btn--sm" @disabled($blocker !== null) @if ($blocker) title="{{ $blocker }}" @endif>Approve</button></form>
                                @endif
                                @if ($v->status !== 'retired')
                                    <form method="POST" action="{{ route('admin.imaging.versions.retire', $v) }}" onsubmit="return confirm('Retire v{{ $v->version }}? It will no longer be offered for deployment.')">@csrf<button type="submit" class="mi-btn mi-btn--sm">Retire</button></form>
                                @endif
                                @if ($v->status !== 'approved')
                                    <form method="POST" action="{{ route('admin.imaging.versions.destroy', $v) }}" onsubmit="return confirm('Delete v{{ $v->version }} and its file? This cannot be undone.')">@csrf<button type="submit" class="mi-btn mi-btn--danger mi-btn--sm">Delete</button></form>
                                @endif
                            </div>
                            @if ($blocker && $v->status !== 'approved')<p class="mx-ver__block" data-imaging-blocker-modern>{{ $blocker }}</p>@endif

                            <details class="mx-fold">
                                <summary>Edit</summary>
                                <form method="POST" action="{{ route('admin.imaging.versions.update', $v) }}" class="mx-form">@csrf
                                    <label class="mx-f mx-wide"><span class="mx-lbl">Notes</span><textarea class="mx-in" name="notes" rows="2" maxlength="2000">{{ $v->notes }}</textarea></label>
                                    <label class="mx-f"><span class="mx-lbl">Pilot computers before fleet use</span><input type="number" min="0" max="50" class="mx-in" name="pilot_required" value="{{ $v->pilot_required }}"><span class="mx-help">How many computers must re-image successfully with this version before it may go to every computer (0 = none).</span></label>
                                    @if ($v->boot_signer === 'unknown')
                                        <label class="mx-f"><span class="mx-lbl">Boot signer (if you know it)</span><select class="mx-in" name="boot_signer"><option value="">unknown</option><option value="pca2011">Microsoft 2011 CA</option><option value="uefi2023">Windows UEFI CA 2023</option><option value="both">both</option></select><span class="mx-help">Which Microsoft certificate signs the image's boot files. DMS reads it itself when the server has wimlib.</span></label>
                                    @endif
                                    <div class="mx-wide"><button type="submit" class="mi-btn mi-btn--sm">Save</button></div>
                                </form>
                            </details>
                            @if ($v->status !== 'approved' && ! in_array($v->generalized_source, ['inspected', 'capture'], true))
                                <details class="mx-fold" data-imaging-attest-modern>
                                    <summary>Confirm what this image is</summary>
                                    <form method="POST" action="{{ route('admin.imaging.versions.attest', $v) }}" class="mx-form">@csrf
                                        <p class="mx-note mx-wide">{{ $wimlib ? 'DMS could not read this from the image.' : 'This server has no wimlib, so DMS cannot look inside images.' }} Microsoft installation media (install.wim) are generalized and contain no DMS agent. A copy of a running PC is not generalized.</p>
                                        <label class="mx-f"><span class="mx-lbl">Generalized with sysprep?</span><select class="mx-in" name="generalized"><option value="yes">Yes</option><option value="no">No</option></select></label>
                                        <label class="mx-f"><span class="mx-lbl">DMS agent installed inside?</span><select class="mx-in" name="contains_agent"><option value="no">No</option><option value="sealed">Yes, sealed (installed with -Sealed or sealed by DMS)</option><option value="yes">Yes, enrolled</option></select></label>
                                        <label class="mx-check mx-wide"><input type="checkbox" name="confirm" value="1" required><span>I checked this. Deploying an image that is not generalized breaks the domain trust of every computer that gets it.</span></label>
                                        <div class="mx-wide"><button type="submit" class="mi-btn mi-btn--sm">Confirm</button></div>
                                    </form>
                                </details>
                            @endif
                        @endif
                    </article>
                </li>
            @endforeach
        </ol>
    @endif

    @if ($canManage)
        <p class="mx-cap">Work on this image</p>

        <details class="mx-sheet mu-lg" style="--i: 2" @if ($versions->isEmpty()) open @endif>
            <summary><span class="mx-sheet__head"><span><span class="mx-sheet__title">Add a version</span><span class="mx-sheet__sub" style="display:block">Choose a checked WIM file and the Windows edition inside it. The version starts as a draft.</span></span></span></summary>
            @if ($readyFiles->isEmpty())
                <p class="mx-note">No checked image file is waiting. Upload one or register one below first.</p>
            @else
                <form method="POST" action="{{ route('admin.imaging.versions.store', $image) }}" class="mx-form mx-form--2" data-imaging-add-version-modern>@csrf
                    <label class="mx-f"><span class="mx-lbl">Windows edition</span>
                        <select class="mx-in" name="source" required>
                            @foreach ($readyFiles as $f)
                                @foreach ($f->metadata['images'] ?? [] as $img)
                                    @continue(! empty($img['not_installable']))
                                    <option value="{{ $f->id }}:{{ $img['index'] }}" translate="no">{{ $f->file_name }} · {{ $img['index'] }}: {{ $img['name'] }} ({{ $img['architecture'] ?? '?' }}, build {{ $img['build'] ?? '?' }})</option>
                                @endforeach
                            @endforeach
                        </select></label>
                    <label class="mx-f"><span class="mx-lbl">Notes (optional)</span><input class="mx-in" name="notes" maxlength="2000" placeholder="What changed in this version"></label>
                    <div class="mx-wide"><button type="submit" class="mi-btn mi-btn--primary">Add version</button></div>
                </form>
            @endif
        </details>

        @if ($canCapture)
            <details class="mx-sheet mu-lg" style="--i: 3">
                <summary><span class="mx-sheet__head"><span><span class="mx-sheet__title">Capture a reference PC</span><span class="mx-sheet__sub" style="display:block">Set one PC up exactly as the lab needs it, then capture it as a new version. DMS removes its engine and its agent (or keeps the agent sealed, see Sealed agent), runs sysprep, captures the disk in WinPE and gives the PC its name, domain membership and agent back. Use a PC without BitLocker and without DMS Native Protection; a virtual machine is the best reference PC.</span></span></span></summary>
                <form method="POST" action="{{ route('admin.imaging.capture', $image) }}" class="mx-form" data-imaging-capture-modern>@csrf
                    <label class="mx-f"><span class="mx-lbl">Reference PC</span><select class="mx-in" name="device_id" required>@foreach ($devices as $d)<option value="{{ $d->id }}" translate="no">{{ $d->hostname }}</option>@endforeach</select></label>
                    <label class="mx-f"><span class="mx-lbl">Reason</span><input class="mx-in" name="reason" required minlength="5" maxlength="500" placeholder="Spring term software"></label>
                    <label class="mx-f"><span class="mx-lbl">Type CAPTURE to confirm</span><input class="mx-in mx-in--confirm" name="confirm" required autocomplete="off" placeholder="CAPTURE"></label>
                    <label class="mx-f mx-wide"><span class="mx-lbl">DMS agent in the image</span><select class="mx-in" name="seal_profile_id"><option value="">Remove it (DMS installs it after each re-image)</option>@foreach ($sealProfiles as $sp)<option value="{{ $sp->id }}">Keep a sealed agent: {{ $sp->name }}</option>@endforeach</select><span class="mx-help">Sealed: the image carries the agent without identity; every PC made from it enrols into the profile's group on its own, also when another tool deploys it.</span></label>
                    <div class="mx-wide"><button type="submit" class="mi-btn mi-btn--danger">Capture this PC</button></div>
                </form>
            </details>
        @endif

        <details class="mx-sheet mu-lg" style="--i: 4">
            <summary><span class="mx-sheet__head"><span class="mx-sheet__title">Image settings</span></span></summary>
            <form method="POST" action="{{ route('admin.imaging.update', $image) }}" class="mx-form mx-form--2">@csrf
                <label class="mx-f"><span class="mx-lbl">Name</span><input class="mx-in" name="name" required maxlength="120" value="{{ $image->name }}"></label>
                <label class="mx-f"><span class="mx-lbl">Description</span><input class="mx-in" name="description" maxlength="1000" value="{{ $image->description }}"></label>
                <div class="mx-wide mx-dock"><button type="submit" class="mi-btn mi-btn--primary">Save</button></div>
            </form>
            @if ($versions->isEmpty())
                <form method="POST" action="{{ route('admin.imaging.destroy', $image) }}" class="mx-dock" style="margin-top:14px" onsubmit="return confirm('Delete this image?')">@csrf<button type="submit" class="mi-btn mi-btn--danger">Delete image</button></form>
            @endif
        </details>

        <p class="mx-cap">Files</p>
    @endif
</div>

@once
<style>
    /* the label below carries the name of the image, so the shared head is not repeated here */
    html[data-ui="modern"] [data-imaging-show] .mi-head.mu-only { display: none !important; }
    html[data-ui="modern"] .mx-label { display: flex; align-items: center; gap: 22px; padding: 24px 28px; border-radius: var(--lg-r-xl); flex-wrap: wrap; }
    html[data-ui="modern"] .mx-disc--lg { width: 104px; height: 104px; }
    html[data-ui="modern"] .mx-label__text { flex: 1; min-width: 220px; }
    html[data-ui="modern"] .mx-label__eyebrow { margin: 0 0 4px; font: 600 11.5px/1.2 var(--lg-font); letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-2); }
    html[data-ui="modern"] .mx-label__name { margin: 0; font: 700 clamp(28px, 4.4vw, 44px)/1.05 var(--lg-font); letter-spacing: -.035em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mx-label__desc { margin: 6px 0 0; font: 400 14px/1.45 var(--lg-font); color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mx-label__stats { display: flex; gap: 20px; flex-wrap: wrap; margin: 14px 0 0; font: 400 13px/1 var(--lg-font); color: var(--lg-text-2); }
    html[data-ui="modern"] .mx-label__stats b { color: var(--lg-text); font-size: 15px; margin-right: 3px; }

    /* the timeline: a rail with a node per version */
    html[data-ui="modern"] .mx-tl { list-style: none; margin: 0; padding: 0; position: relative; display: grid; gap: 14px; }
    html[data-ui="modern"] .mx-tl::before { content: ""; position: absolute; left: 13px; top: 18px; bottom: 18px; width: 2px; border-radius: 2px; background: linear-gradient(rgba(255, 255, 255, .5), rgba(255, 255, 255, .1)); transform-origin: top; animation: mx-drop .9s .2s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mx-tl__item { position: relative; padding-left: 40px; animation: mx-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 70ms + .15s); }
    html[data-ui="modern"] .mx-tl__node { position: absolute; left: 0; top: 22px; width: 28px; height: 28px; display: grid; place-items: center; border-radius: 50%; background: rgba(20, 20, 26, .85); box-shadow: 0 0 0 1px rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mx-tl__item[data-status="approved"] .mi-dot { animation: none; }
    html[data-ui="modern"] .mx-ver { display: grid; gap: 14px; padding: 18px 22px; border-radius: var(--lg-r-lg); }
    html[data-ui="modern"] .mx-tl__item[data-status="approved"] .mx-ver { box-shadow: 0 0 0 1.5px rgba(255, 255, 255, .5), var(--lg-shadow); }
    html[data-ui="modern"] .mx-tl__item[data-status="retired"] .mx-ver { opacity: .78; }
    html[data-ui="modern"] .mx-ver__top { display: flex; justify-content: space-between; gap: 14px; flex-wrap: wrap; align-items: flex-start; }
    html[data-ui="modern"] .mx-ver__num { margin: 0; font: 700 28px/1 var(--lg-font); letter-spacing: -.03em; }
    html[data-ui="modern"] .mx-ver__what { margin: 6px 0 0; font: 500 14px/1.4 var(--lg-font); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mx-ver__dim { font: 400 12.5px/1.4 var(--lg-font); color: var(--lg-text-2); }
    html[data-ui="modern"] .mx-ver__state { display: flex; flex-direction: column; align-items: flex-end; gap: 6px; }
    html[data-ui="modern"] .mx-ver__notes { margin: 0; padding: 10px 14px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); font: 400 13.5px/1.45 var(--lg-font); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mx-ver__facts { grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 8px 22px; }
    html[data-ui="modern"] .mx-ver__facts > div { flex-direction: column; justify-content: flex-start; gap: 2px; }
    html[data-ui="modern"] .mx-ver__facts dd { text-align: left; }
    html[data-ui="modern"] .mx-tag { display: inline-block; padding: 2px 9px; margin-right: 6px; border-radius: 999px; background: rgba(255, 255, 255, .1); font: 600 12px/1.4 var(--lg-font); }
    html[data-ui="modern"] .mx-tag--ok { color: var(--lg-ok, #34d399); }
    html[data-ui="modern"] .mx-tag--bad { color: var(--lg-bad, #fb7185); }
    html[data-ui="modern"] .mx-tag--warn { color: var(--lg-warn, #fbbf24); }
    html[data-ui="modern"] .mx-ver__agent { margin: 0; font: 500 12.5px/1.4 var(--lg-font); }
    html[data-ui="modern"] .mx-ver__agent--ok { color: var(--lg-ok, #34d399); }
    html[data-ui="modern"] .mx-ver__agent--bad { color: var(--lg-bad, #fb7185); }
    html[data-ui="modern"] .mx-ver__block { margin: 0; font: 400 12.5px/1.45 var(--lg-font); color: var(--lg-warn, #fbbf24); }
    html[data-ui="modern"] .mx-fold { border-top: 1px solid var(--lg-sep); padding-top: 10px; }
    html[data-ui="modern"] .mx-fold > summary { cursor: pointer; list-style: none; font: 600 13px/1.2 var(--lg-font); color: var(--lg-text-2); padding: 4px 0; }
    html[data-ui="modern"] .mx-fold > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .mx-fold > summary::before { content: "+"; display: inline-block; width: 18px; font-weight: 700; }
    html[data-ui="modern"] .mx-fold[open] > summary::before { content: "\2212"; }
    html[data-ui="modern"] .mx-fold > summary:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 3px; border-radius: 6px; }
    html[data-ui="modern"] .mx-fold > .mx-form { margin-top: 12px; }
    @media (max-width: 560px) {
        html[data-ui="modern"] .mx-label { padding: 18px; gap: 14px; }
        html[data-ui="modern"] .mx-disc--lg { width: 72px; height: 72px; }
        html[data-ui="modern"] .mx-ver { padding: 16px; }
        html[data-ui="modern"] .mx-ver__state { align-items: flex-start; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mx-tl::before, html[data-ui="modern"] .mx-tl__item { animation: none !important; }
    }
</style>
@endonce
