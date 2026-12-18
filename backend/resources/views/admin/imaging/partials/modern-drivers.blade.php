{{--
    Modern view, Imaging > Driver packs: "The driver shelf". Packs are cards (what model, how many drivers, used or not) with the same toggle and
    delete forms; the fleet models are an inset list with a covered / not covered mark; the add form is a collapsible sheet.
    Expects $packs, $models, $canManage, $files (from the page).
--}}
@php $mdReady = $files->where('status', 'ready'); @endphp
<div class="mu-only mx" data-img-modern="drivers">
    <section class="mx-plate mu-lg" style="--i: 0">
        <span class="mi-dot" aria-hidden="true"></span>
        <div>
            After an image is applied, DMS adds the drivers of the matching pack offline (<code>dism /Add-Driver</code>), so one image works on
            different models. A pack is a zip of extracted driver folders (with .inf files), not an installer. Unsigned drivers are not added.
        </div>
    </section>

    @if ($packs->isEmpty())
        <section class="mi-empty mu-lg" style="--i: 1">
            <span class="mx-disc mx-disc--off" style="display:block;margin:0 auto" aria-hidden="true"></span>
            <h3>None yet</h3>
            <p>Computers that Windows already supports need no pack. Add one per model that needs extra drivers.</p>
        </section>
    @else
        <div class="mx-cards" style="--i: 1" data-imaging-packs-modern>
            @foreach ($packs as $pack)
                <article class="mx-card mu-lg" style="--i: {{ $loop->index }}" data-imaging-pack-card="{{ $pack->id }}" @if ($pack->status === 'active') data-lit="1" @endif>
                    <div class="mx-card__top">
                        <div>
                            <h3 class="mx-card__name" translate="no">{{ $pack->label }}</h3>
                            <p class="mx-card__sub" translate="no">{{ $pack->manufacturer }} {{ $pack->model }}@if ($pack->sku) &middot; SKU {{ $pack->sku }}@endif &middot; {{ $pack->architecture }}</p>
                        </div>
                        <span class="mi-chip"><span class="mi-dot {{ $pack->status === 'active' ? 'mi-dot--ok' : '' }}" aria-hidden="true"></span>{{ $pack->status === 'active' ? 'used' : 'not used' }}</span>
                    </div>
                    @if ($pack->notes)<p class="mx-card__sub" translate="no">{{ $pack->notes }}</p>@endif
                    <p class="mx-card__sub"><span translate="no">{{ (int) ($pack->file?->metadata['inf_files'] ?? 0) }}</span> drivers, <span translate="no">{{ \App\Services\Imaging\ChunkedUploadService::humanBytes((int) $pack->file?->expected_bytes) }}</span></p>
                    @if ($canManage)
                        <div class="mx-card__foot">
                            <form method="POST" action="{{ route('admin.imaging.drivers.toggle', $pack) }}">@csrf<button type="submit" class="mi-btn mi-btn--sm">{{ $pack->status === 'active' ? 'Stop using' : 'Use again' }}</button></form>
                            <form method="POST" action="{{ route('admin.imaging.drivers.destroy', $pack) }}" onsubmit="return confirm('Delete this driver pack?')">@csrf<button type="submit" class="mi-btn mi-btn--sm mi-btn--danger">Delete</button></form>
                        </div>
                    @endif
                </article>
            @endforeach
        </div>
    @endif

    <p class="mx-cap">Models in your fleet</p>
    @if ($models === [])
        <section class="mi-empty mu-lg" style="--i: 2">
            <h3>No model reported yet</h3>
            <p>The agents report manufacturer and model with their inventory.</p>
        </section>
    @else
        <ul class="mx-list mu-lg" style="--i: 2" data-imaging-models-modern>
            @foreach ($models as $m)
                @php $covered = $packs->first(fn ($p) => $p->matches($m['manufacturer'], $m['model'], $m['sku'])); @endphp
                <li class="mx-li">
                    <span class="mi-dot {{ $covered ? 'mi-dot--ok' : 'mi-dot--warn' }}" aria-hidden="true"></span>
                    <div class="mx-li__text">
                        <span class="mx-li__title" translate="no">{{ $m['manufacturer'] }} {{ $m['model'] }}</span>
                        <span class="mx-li__sub">@if ($m['sku'])SKU <span translate="no">{{ $m['sku'] }}</span> &middot; @endif Computers <span translate="no">{{ $m['count'] }}</span></span>
                    </div>
                    <span class="mx-li__end">@if ($covered)<span translate="no">{{ $covered->label }}</span>@else none @endif</span>
                </li>
            @endforeach
        </ul>
        <p class="mx-note">Reported by the agents. Use exactly these names for a pack.</p>
    @endif

    @if ($canManage)
        <details class="mx-sheet mu-lg" style="--i: 3" @if ($errors->any() || old('label')) open @endif>
            <summary><span class="mx-sheet__head"><span><span class="mx-sheet__title" style="display:block">Add a driver pack</span></span></span></summary>
            @if ($mdReady->isEmpty())
                <p class="mx-sheet__sub">Upload a driver zip below first.</p>
            @else
                <form method="POST" action="{{ route('admin.imaging.drivers.store') }}" class="mx-form" data-imaging-pack-create-modern>@csrf
                    <label class="mx-f" for="m-d-label"><span class="mx-lbl">Name</span><input id="m-d-label" class="mx-in" name="label" required maxlength="120" value="{{ old('label') }}" placeholder="Dell OptiPlex 7010 - Windows 11"></label>
                    <label class="mx-f" for="m-d-man"><span class="mx-lbl">Manufacturer</span><input id="m-d-man" class="mx-in" name="manufacturer" required maxlength="120" value="{{ old('manufacturer') }}" placeholder="Dell Inc."></label>
                    <label class="mx-f" for="m-d-model"><span class="mx-lbl">Model</span><input id="m-d-model" class="mx-in" name="model" required maxlength="160" value="{{ old('model') }}" placeholder="OptiPlex 7010"></label>
                    <label class="mx-f" for="m-d-sku"><span class="mx-lbl">SKU (optional)</span><input id="m-d-sku" class="mx-in" name="sku" maxlength="80" value="{{ old('sku') }}"></label>
                    <label class="mx-f" for="m-d-arch"><span class="mx-lbl">Architecture</span><select id="m-d-arch" class="mx-in" name="architecture"><option value="amd64">amd64</option><option value="arm64">arm64</option></select></label>
                    <label class="mx-f" for="m-d-file"><span class="mx-lbl">Driver zip</span><select id="m-d-file" class="mx-in" name="file_id" required>@foreach ($mdReady as $f)<option value="{{ $f->id }}" translate="no">{{ $f->file_name }} ({{ (int) ($f->metadata['inf_files'] ?? 0) }} drivers)</option>@endforeach</select></label>
                    <label class="mx-f mx-wide" for="m-d-notes"><span class="mx-lbl">Notes (optional)</span><input id="m-d-notes" class="mx-in" name="notes" maxlength="2000" value="{{ old('notes') }}"></label>
                    <div class="mx-wide mx-dock"><button type="submit" class="mi-btn mi-btn--primary">Add driver pack</button></div>
                </form>
            @endif
        </details>
    @endif
</div>
