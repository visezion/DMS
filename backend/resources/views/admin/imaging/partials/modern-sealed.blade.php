{{--
    Modern view, Imaging > Sealed agent: "The vault". Each profile is a key card (name, group, a meter of the PCs enrolled, the date it stops working, a state mark) with the
    same Show token / Revoke forms; a revealed image token is a dark display plate with its install commands. Creating a profile and sealing a reference PC are folding
    sheets with the same fields, confirmation word (SEAL) and form action script as the classic page (which stays underneath, hidden by data-img-classic).
    Expects $profiles, $revealed, $groups, $devices, $minAgent, $canDeploy.
--}}
@php $mdActive = $profiles->filter(fn ($p) => $p->state() === 'active'); @endphp
<div class="mu-only mx mx-vault" data-img-modern="sealed">
    <section class="mx-plate mu-lg" style="--i: 0">
        <span class="mi-dot" aria-hidden="true"></span>
        <div>A sealed agent is installed in a reference PC but has no identity: only the server address and the image token of a profile below.
            It stays silent on the reference PC. After <code>sysprep /generalize</code>, every PC made from the image (by DMS, a USB kit or any other
            imaging tool) creates its own keys at first start and enrols into the profile's group by itself. Images with a sealed agent can be approved
            for fleet use; images with an enrolled agent cannot.</div>
    </section>

    @if ($revealed)
        <section class="mx-sheet mu-lg mx-token" style="--i: 1" data-imaging-seal-token-modern>
            <div class="mx-sheet__head"><div>
                <h2 class="mx-sheet__title"><span>Image token of</span> <span translate="no">{{ $revealed['profile']->name }}</span></h2>
                <p class="mx-sheet__sub"><span>Anyone with this token can enrol PCs into</span> <strong>@if ($revealed['profile']->group)<span translate="no">{{ $revealed['profile']->group->name }}</span>@else<span>the group</span>@endif</strong><span>.</span> <span>This stays so until the profile expires or is revoked. It is baked into every image sealed with it: revoke the profile if an image leaks.</span></p>
            </div></div>
            <p class="mx-lbl">Token</p>
            <pre class="mx-screen" data-seal-token-modern>{{ $revealed['token'] }}</pre>
            <p class="mx-lbl" style="margin-top:14px">Install a sealed agent on a fresh reference PC (never enrolled)</p>
            <pre class="mx-screen" data-seal-commands-modern>{{ $revealed['commands'] }}</pre>
            <p class="mx-note" style="margin-top:10px"><span>A reference PC that already has an enrolled agent is sealed from the "Seal a reference PC" section below instead.</span> <span>Or capture it through DMS and choose "Keep a sealed agent" under "DMS agent in the image".</span></p>
        </section>
    @endif

    @if ($profiles->isEmpty())
        <section class="mi-empty mu-lg" style="--i: 1">
            <span class="mx-disc mx-disc--off mx-disc--spin" aria-hidden="true" style="margin: 0 auto"></span>
            <h3>No profile yet</h3>
            <p>Create one below; it gives you the image token.</p>
        </section>
    @else
        <div class="mx-cards" data-imaging-seal-list-modern>
            @foreach ($profiles as $p)
                @php
                    $state = $p->state();
                    $used = (int) ($p->token?->use_count ?? 0);
                    $pct = $p->max_uses > 0 ? min(100, (int) round($used / $p->max_uses * 100)) : 0;
                @endphp
                <article class="mx-card mx-key mu-lg" style="--i: {{ $loop->index }}" data-imaging-seal-card="{{ $p->id }}" data-lit="{{ $state === 'active' ? '1' : '0' }}">
                    <div class="mx-card__top">
                        <div>
                            <h3 class="mx-card__name" translate="no">{{ $p->name }}</h3>
                            <p class="mx-card__sub">@if ($p->group)<span translate="no">{{ $p->group->name }}</span>@else<span>deleted group</span>@endif</p>
                        </div>
                        <span class="mi-chip"><span class="mi-dot {{ $state === 'active' ? 'mi-dot--ok' : (in_array($state, ['revoked', 'expired', 'used up'], true) ? '' : 'mi-dot--warn') }}" aria-hidden="true"></span>{{ $state }}</span>
                    </div>
                    <p class="mx-key__rules">{{ $p->domain_join ? 'joins the domain' : 'no domain join' }}, {{ $p->reuse_records ? 'keeps the record of a known PC' : 'always a new record' }}</p>
                    <div>
                        <div class="mx-meter-label"><span>PCs enrolled</span><b>{{ $used }} / {{ $p->max_uses }}</b></div>
                        <div class="mx-meter" role="progressbar" aria-label="PCs enrolled" aria-valuemin="0" aria-valuemax="{{ $p->max_uses }}" aria-valuenow="{{ $used }}"><i style="--p: {{ $pct }}%"></i></div>
                    </div>
                    <dl class="mx-facts"><div><dt>Valid until</dt><dd>{{ \App\Support\Protection\ProtectionFormat::dateTime($p->expires_at) }}</dd></div></dl>
                    @if ($canDeploy && $state === 'active')
                        <div class="mx-card__foot">
                            <form method="POST" action="{{ route('admin.imaging.sealed.token', $p) }}">@csrf<button type="submit" class="mi-btn mi-btn--primary mi-btn--sm">Show token</button></form>
                            <form method="POST" action="{{ route('admin.imaging.sealed.revoke', $p) }}" onsubmit="return confirm('Revoke this profile? Images sealed with it stop enrolling new PCs (PCs already enrolled keep working).')">@csrf<button type="submit" class="mi-btn mi-btn--danger mi-btn--sm">Revoke</button></form>
                        </div>
                    @endif
                </article>
            @endforeach
        </div>
    @endif

    @if ($canDeploy)
        <details class="mx-sheet mu-lg" style="--i: 4" @if ($profiles->isEmpty() || $errors->has('name') || $errors->has('group_id') || $errors->has('max_uses') || $errors->has('days')) open @endif>
            <summary><span class="mx-sheet__head"><span class="mx-sheet__title">Create a profile</span></span></summary>
            <form method="POST" action="{{ route('admin.imaging.sealed.store') }}" class="mx-form" data-imaging-seal-create-modern>@csrf
                <label class="mx-f"><span class="mx-lbl">Name</span><input class="mx-in" name="name" required maxlength="120" value="{{ old('name', 'Lab image 2027') }}"></label>
                <label class="mx-f"><span class="mx-lbl">Group the PCs join</span><select class="mx-in" name="group_id">@foreach ($groups as $g)<option value="{{ $g->id }}" translate="no" @selected((string) old('group_id') === (string) $g->id)>{{ $g->name }}</option>@endforeach</select></label>
                <label class="mx-f"><span class="mx-lbl">PCs it may enrol</span><input type="number" min="1" max="5000" class="mx-in" name="max_uses" value="{{ old('max_uses', 200) }}"></label>
                <label class="mx-f"><span class="mx-lbl">Valid for days</span><input type="number" min="1" max="730" class="mx-in" name="days" value="{{ old('days', 365) }}"><span class="mx-help">As long as the image will be used (up to 2 years).</span></label>
                <label class="mx-check mx-wide"><input type="checkbox" name="domain_join" value="1" @checked(old('domain_join'))><span>Join the PCs to the domain after they enrol (offline domain join; for images deployed without their own domain join)</span></label>
                <label class="mx-check mx-wide"><input type="checkbox" name="reuse_records" value="1" @checked($errors->any() ? old('reuse_records') : true)><span>Keep the record of a PC that was in the group before (same SMBIOS UUID and serial number, silent for {{ \App\Services\Imaging\AgentSealService::REUSE_SILENT_MINUTES }} minutes)</span></label>
                <div class="mx-wide mx-dock"><button type="submit" class="mi-btn mi-btn--primary">Create profile</button></div>
            </form>
        </details>

        <details class="mx-sheet mu-lg" style="--i: 5" @if ($errors->has('device_id') || $errors->has('reason') || $errors->has('confirm')) open @endif>
            <summary><span class="mx-sheet__head"><span><span class="mx-sheet__title">Seal a reference PC</span><span class="mx-sheet__sub" style="display:block">For a reference PC whose agent is enrolled (agent {{ $minAgent }} or newer). At its next check-in the agent removes its identity (keys, certificate, device id) and keeps only the image token; its record here stops reporting. Run <code>sysprep /generalize /oobe /shutdown</code> next and capture the image. Not for a PC with Native Protection.</span></span></span></summary>
            @if ($mdActive->isEmpty())
                <p class="mx-note">Create a profile first.</p>
            @else
                <form method="POST" action="{{ route('admin.imaging.sealed.seal', $mdActive->first()) }}" class="mx-form" data-imaging-seal-pc-modern
                      onsubmit="this.action = this.dataset.base.replace('__P__', this.querySelector('[name=profile]').value)" data-base="{{ route('admin.imaging.sealed.seal', ['profile' => '__P__']) }}">@csrf
                    <label class="mx-f"><span class="mx-lbl">Reference PC</span><select class="mx-in" name="device_id">@foreach ($devices as $d)<option value="{{ $d->id }}" translate="no" @selected((string) old('device_id') === (string) $d->id)>{{ $d->hostname }} ({{ __('imaging.agent_label') }} {{ $d->agent_version ?: '?' }})</option>@endforeach</select></label>
                    <label class="mx-f"><span class="mx-lbl">Profile</span><select class="mx-in" name="profile">@foreach ($mdActive as $p)<option value="{{ $p->id }}" translate="no" @selected((string) old('profile') === (string) $p->id)>{{ $p->name }}</option>@endforeach</select></label>
                    <label class="mx-f"><span class="mx-lbl">Reason</span><input class="mx-in" name="reason" required minlength="5" maxlength="500" value="{{ old('reason') }}"></label>
                    <label class="mx-f"><span class="mx-lbl">Type SEAL to confirm</span><input class="mx-in mx-in--confirm" name="confirm" required autocomplete="off" placeholder="SEAL"><span class="mx-help">Type the word SEAL in capital letters, in English, whatever the language of the page.</span></label>
                    <div class="mx-wide mx-dock"><button type="submit" class="mi-btn mi-btn--danger">Seal this PC</button></div>
                </form>
            @endif
        </details>
    @endif
</div>

@once
<style>
    html[data-ui="modern"] .mx-screen { margin: 6px 0 0; padding: 14px 16px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .45); border: 1px solid var(--lg-sep); color: #f4f4f5; font: 500 12.5px/1.55 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; white-space: pre-wrap; overflow-wrap: anywhere; user-select: all; overflow-x: auto; }
    html[data-ui="modern"] .mx-token { box-shadow: 0 0 0 1.5px rgba(255, 255, 255, .5), var(--lg-shadow); }
    html[data-ui="modern"] .mx-key__rules { margin: 0; font: 400 12.5px/1.45 var(--lg-font); color: var(--lg-text-2); }
</style>
@endonce
