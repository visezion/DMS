{{--
    Modern view, Imaging > Boot environments: "The cartridge bay". Each WinPE build is a cartridge card (the active one is lit with a pulsing mark) with
    its facts and the same Activate / Retire / Delete forms; the add form is a collapsible sheet. The uploaders stay as the classic cards below.
    Expects $environments, $canManage, $readyWim, $readySdi, $signer (from the page).
--}}
<div class="mu-only mx" data-img-modern="boot">
    <section class="mx-plate mu-lg" style="--i: 0">
        <span class="mi-dot" aria-hidden="true"></span>
        <div>
            A computer re-images itself by starting a small Windows (WinPE) from its own disk. DMS does not ship WinPE: build it once on any
            Windows PC with the free Microsoft ADK and its WinPE add-on, using <code>dmsfreeze recovery build-winpe</code>, then upload the
            resulting <code>boot.wim</code> and <code>boot.sdi</code> here. Rebuild it with a current ADK when your PCs move to the Windows UEFI CA 2023 boot files.
        </div>
    </section>

    @if ($environments->isEmpty())
        <section class="mi-empty mu-lg" style="--i: 1">
            <span class="mx-disc mx-disc--off" style="display:block;margin:0 auto" aria-hidden="true"></span>
            <h3>None yet</h3>
            <p>Upload boot.wim and boot.sdi below, then add and activate a boot environment.</p>
        </section>
    @else
        <div class="mx-cards" style="--i: 1" data-imaging-boot-modern>
            @foreach ($environments as $env)
                @php $mbActive = $env->status === 'active'; @endphp
                <article class="mx-card mu-lg" style="--i: {{ $loop->index }}" data-imaging-boot-env-card="{{ $env->id }}" data-status="{{ $env->status }}" @if ($mbActive) data-lit="1" @endif>
                    <div class="mx-card__top">
                        <div>
                            <h3 class="mx-card__name" translate="no">{{ $env->label }}</h3>
                            <p class="mx-card__sub" translate="no">boot.wim {{ \App\Services\Imaging\ChunkedUploadService::humanBytes((int) $env->wimFile?->expected_bytes) }}, SHA-256 {{ substr((string) $env->wimFile?->sha256, 0, 12) }}…</p>
                        </div>
                        <span class="mi-chip"><span class="mi-dot {{ $mbActive ? 'mi-dot--ok' : '' }}" aria-hidden="true"></span>{{ $env->status }}</span>
                    </div>
                    @if ($env->notes)<p class="mx-card__sub" translate="no">{{ $env->notes }}</p>@endif
                    <dl class="mx-facts">
                        <div><dt>Architecture</dt><dd translate="no">{{ $env->architecture }}</dd></div>
                        <div><dt>ADK</dt><dd>@if ($env->adk_version)<span translate="no">{{ $env->adk_version }}</span>@else not given @endif</dd></div>
                        <div><dt>Boot signer</dt><dd>{{ $signer[$env->boot_signer] ?? $env->boot_signer }}</dd></div>
                        <div><dt>Drivers added</dt><dd>@if ($env->drivers)<span translate="no">{{ implode(', ', $env->drivers) }}</span>@else none (only drivers built into Windows) @endif</dd></div>
                    </dl>
                    @if ($canManage)
                        <div class="mx-card__foot">
                            @if ($env->status !== 'active')
                                <form method="POST" action="{{ route('admin.imaging.boot.activate', $env) }}">@csrf<button type="submit" class="mi-btn mi-btn--sm mi-btn--primary">Activate</button></form>
                                <form method="POST" action="{{ route('admin.imaging.boot.destroy', $env) }}" onsubmit="return confirm('Delete this boot environment and its files?')">@csrf<button type="submit" class="mi-btn mi-btn--sm mi-btn--danger">Delete</button></form>
                            @else
                                <form method="POST" action="{{ route('admin.imaging.boot.retire', $env) }}" onsubmit="return confirm('Retire the active boot environment? Computers cannot re-image until another one is active.')">@csrf<button type="submit" class="mi-btn mi-btn--sm">Retire</button></form>
                            @endif
                        </div>
                    @endif
                </article>
            @endforeach
        </div>
    @endif

    @if ($canManage)
        <details class="mx-sheet mu-lg" style="--i: 2" @if ($errors->any() || old('label')) open @endif>
            <summary><span class="mx-sheet__head"><span><span class="mx-sheet__title" style="display:block">Add a boot environment</span><span class="mx-sheet__sub" style="display:block">Choose the checked boot.wim and boot.sdi of one build.</span></span></span></summary>
            @if ($readyWim->isEmpty() || $readySdi->isEmpty())
                <p class="mx-sheet__sub">Upload a boot.wim and a boot.sdi below first.</p>
            @else
                <form method="POST" action="{{ route('admin.imaging.boot.store') }}" class="mx-form mx-form--2" data-imaging-boot-create-modern>@csrf
                    <label class="mx-f" for="m-b-label"><span class="mx-lbl">Name</span><input id="m-b-label" class="mx-in" name="label" required maxlength="120" value="{{ old('label') }}" placeholder="WinPE 24H2 with Intel RST"></label>
                    <label class="mx-f" for="m-b-adk"><span class="mx-lbl">ADK version (optional)</span><input id="m-b-adk" class="mx-in" name="adk_version" maxlength="40" value="{{ old('adk_version') }}" placeholder="10.1.26100.2454"></label>
                    <label class="mx-f" for="m-b-wim"><span class="mx-lbl">boot.wim</span><select id="m-b-wim" class="mx-in" name="wim_file_id" required>@foreach ($readyWim as $f)<option value="{{ $f->id }}" translate="no">{{ $f->file_name }} ({{ $f->created_at?->format('Y-m-d H:i') }})</option>@endforeach</select></label>
                    <label class="mx-f" for="m-b-sdi"><span class="mx-lbl">boot.sdi</span><select id="m-b-sdi" class="mx-in" name="sdi_file_id" required>@foreach ($readySdi as $f)<option value="{{ $f->id }}" translate="no">{{ $f->file_name }} ({{ $f->created_at?->format('Y-m-d H:i') }})</option>@endforeach</select></label>
                    <label class="mx-f" for="m-b-signer"><span class="mx-lbl">Boot signer</span><select id="m-b-signer" class="mx-in" name="boot_signer"><option value="unknown">I do not know</option><option value="pca2011">Microsoft 2011 CA</option><option value="uefi2023">Windows UEFI CA 2023</option><option value="both">both</option></select><span class="mx-help">Built with ADK 10.1.26100.2454 or later and /bootex: Windows UEFI CA 2023. Older ADK: Microsoft 2011 CA.</span></label>
                    <label class="mx-f" for="m-b-notes"><span class="mx-lbl">Notes (optional)</span><input id="m-b-notes" class="mx-in" name="notes" maxlength="2000" value="{{ old('notes') }}"></label>
                    <label class="mx-f mx-wide" for="m-b-drivers"><span class="mx-lbl">Storage and network drivers added (one per line, optional)</span><textarea id="m-b-drivers" class="mx-in" name="drivers" rows="3" maxlength="4000">{{ old('drivers') }}</textarea><span class="mx-help">Used to warn before re-imaging a computer whose disk controller WinPE would not see (for example Intel VMD/RST).</span></label>
                    <div class="mx-wide mx-dock"><button type="submit" class="mi-btn mi-btn--primary">Add boot environment</button></div>
                </form>
            @endif
        </details>
    @endif
</div>
