{{--
    Modern view, Imaging > USB kits: "The stick tray". Every kit is a card shaped like a USB stick (a connector plate on top, a use meter that fills as PCs
    enrol, the image, the group and the name pattern, the date it stops working) with the same Configuration / Revoke forms and confirmations as the classic table.
    Creating a kit is a folding sheet. Reads $kits, $groups, $versions, $canDeploy; the classic page stays underneath (hidden by data-img-classic).
--}}
<div class="mu-only mx mx-tray" data-img-modern="kits">
    <section class="mx-plate mu-lg" style="--i: 0">
        <span class="mi-dot" aria-hidden="true"></span>
        <div>A kit puts an approved image on PCs that cannot re-image themselves (new, empty or broken). Build the stick on a Windows PC that has the
            Microsoft ADK: download the <a href="{{ route('admin.imaging.kits.tool') }}">DMS kit tool</a> and the kit configuration, then run
            <code>New-DmsImagingKit.ps1 -Config dms-kit.json -DiskNumber &lt;n&gt;</code> (a 32 GB stick or larger; it is erased).
            Boot a PC from the stick: it chooses the internal disk (asks you to type its number unless the kit allows unattended wiping), applies the image,
            names the PC from the pattern, enrols it into the group and DMS joins it to the domain.</div>
    </section>

    @if ($kits->isEmpty())
        <section class="mi-empty mu-lg" style="--i: 1">
            <span class="mx-disc mx-disc--off mx-disc--spin" aria-hidden="true" style="margin: 0 auto"></span>
            <h3>No kit yet</h3>
            <p>Create one below (it needs an approved version that passed its pilot).</p>
        </section>
    @else
        <div class="mx-cards" data-imaging-kit-list-modern>
            @foreach ($kits as $k)
                @php
                    $used = (int) ($k->token?->use_count ?? 0);
                    $pct = $k->max_uses > 0 ? min(100, (int) round($used / $k->max_uses * 100)) : 0;
                    $usable = $k->isUsable();
                @endphp
                <article class="mx-card mx-stick mu-lg" style="--i: {{ $loop->index }}" data-imaging-kit-card="{{ $k->id }}" data-lit="{{ $usable ? '1' : '0' }}">
                    <div class="mx-stick__plug" aria-hidden="true"><i></i><i></i></div>
                    <div class="mx-card__top">
                        <div>
                            <h3 class="mx-card__name" translate="no">{{ $k->name }}</h3>
                            <p class="mx-card__sub"><span translate="no">{{ $k->version?->image?->name }}</span> v{{ $k->version?->version }}</p>
                        </div>
                        <span class="mi-chip"><span class="mi-dot {{ $k->revoked_at ? 'mi-dot--bad' : ($usable ? 'mi-dot--ok' : 'mi-dot--warn') }}" aria-hidden="true"></span>{{ $k->revoked_at ? 'revoked' : $k->expires_at->format('Y-m-d') }}</span>
                    </div>
                    <dl class="mx-facts">
                        <div><dt>Group</dt><dd>@if ($groups->get($k->group_id))<span translate="no">{{ $groups->get($k->group_id)->name }}</span>@else<span>deleted group</span>@endif</dd></div>
                        <div><dt>Computer names</dt><dd><code>{{ $k->name_pattern }}</code></dd></div>
                        @if ($k->domain_join)<div><dt>Domain</dt><dd>joins the domain</dd></div>@endif
                    </dl>
                    @if ($k->unattended_wipe)<p class="mx-stick__warn"><span class="mi-dot mi-dot--warn" aria-hidden="true"></span>wipes without asking when there is one disk</p>@endif
                    <div>
                        <div class="mx-meter-label"><span>Used</span><b>{{ $used }} / {{ $k->max_uses }}</b></div>
                        <div class="mx-meter" role="progressbar" aria-label="Used" aria-valuemin="0" aria-valuemax="{{ $k->max_uses }}" aria-valuenow="{{ $used }}"><i style="--p: {{ $pct }}%"></i></div>
                    </div>
                    @if ($canDeploy && $usable)
                        <div class="mx-card__foot">
                            <form method="POST" action="{{ route('admin.imaging.kits.configuration', $k) }}" onsubmit="return confirm('Download the kit configuration? It contains a new enrollment token; sticks built from an earlier download stop enrolling new PCs.')">@csrf<button type="submit" class="mi-btn mi-btn--primary mi-btn--sm">Configuration</button></form>
                            <form method="POST" action="{{ route('admin.imaging.kits.revoke', $k) }}" onsubmit="return confirm('Revoke this kit? Its sticks stop enrolling PCs.')">@csrf<button type="submit" class="mi-btn mi-btn--danger mi-btn--sm">Revoke</button></form>
                        </div>
                    @endif
                </article>
            @endforeach
        </div>
    @endif

    @if ($canDeploy)
        <details class="mx-sheet mu-lg" style="--i: 4" @if ($kits->isEmpty() || $errors->any()) open @endif>
            <summary><span class="mx-sheet__head"><span class="mx-sheet__title">Create a kit</span></span></summary>
            @if ($versions->isEmpty())
                <p class="mx-note">No approved version has passed its pilot yet.</p>
            @else
                <form method="POST" action="{{ route('admin.imaging.kits.store') }}" class="mx-form" data-imaging-kit-create-modern>@csrf
                    <label class="mx-f"><span class="mx-lbl">Name</span><input class="mx-in" name="name" required maxlength="120" value="{{ old('name', 'Lab 2 kit') }}"></label>
                    <label class="mx-f"><span class="mx-lbl">Image version</span><select class="mx-in" name="golden_image_version_id">@foreach ($versions as $v)<option value="{{ $v->id }}">{{ $v->image->name }} v{{ $v->version }}</option>@endforeach</select></label>
                    <label class="mx-f"><span class="mx-lbl">Group the PCs join</span><select class="mx-in" name="group_id">@foreach ($groups as $g)<option value="{{ $g->id }}" translate="no">{{ $g->name }}</option>@endforeach</select></label>
                    <label class="mx-f"><span class="mx-lbl">Computer names</span><input class="mx-in" name="name_pattern" required maxlength="40" value="{{ old('name_pattern', 'LAB2-{serial}') }}"><span class="mx-help">Prefix (up to 10 characters) + {serial}, {mac} or {n:3} (a counter). Names are cut to 15 characters.</span></label>
                    <label class="mx-f"><span class="mx-lbl">PCs it may enrol</span><input type="number" min="1" max="1000" class="mx-in" name="max_uses" value="{{ old('max_uses', 30) }}"></label>
                    <label class="mx-f"><span class="mx-lbl">Valid for days</span><input type="number" min="1" max="30" class="mx-in" name="days" value="{{ old('days', 14) }}"></label>
                    <label class="mx-check mx-wide"><input type="checkbox" name="domain_join" value="1" checked><span>Join the PCs to the domain (offline, after they enrol)</span></label>
                    <label class="mx-check mx-wide"><input type="checkbox" name="unattended_wipe" value="1"><span>Wipe without asking when the PC has exactly one internal disk (for mass imaging; otherwise someone types the disk number)</span></label>
                    <div class="mx-wide mx-dock"><button type="submit" class="mi-btn mi-btn--primary">Create kit</button></div>
                </form>
            @endif
        </details>
    @endif
</div>

@once
<style>
    html[data-ui="modern"] .mx-stick { position: relative; padding-top: 34px; overflow: hidden; }
    html[data-ui="modern"] .mx-stick__plug { position: absolute; top: 0; left: 50%; transform: translateX(-50%); width: 78px; height: 16px; border-radius: 0 0 8px 8px; background: linear-gradient(#d4d4d8, #a1a1aa); display: flex; gap: 14px; justify-content: center; align-items: center; box-shadow: inset 0 -1px 0 rgba(0, 0, 0, .25); }
    html[data-ui="modern"] .mx-stick__plug i { width: 9px; height: 6px; border-radius: 2px; background: rgba(14, 14, 18, .7); }
    html[data-ui="modern"] .mx-stick[data-lit="0"] { opacity: .8; }
    html[data-ui="modern"] .mx-stick__warn { margin: 0; display: flex; gap: 8px; align-items: center; font: 500 12.5px/1.4 var(--lg-font); color: var(--lg-warn, #fbbf24); }
    html[data-ui="modern"] .mx-stick .mx-facts code { font-size: 12px; }
</style>
@endonce
