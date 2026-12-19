{{--
    Modern view, Assets > Asset register > Add or edit an asset ("the intake sheet"): the form is a sheet in four sections with a side rail that
    shows the tag being filled in, as inset grouped fields (identity, owner and location, purchase and warranty, notes) and a sticky save dock.
    Included by admin/assets/register/form.blade.php; reads $a, $v, $suggestedTag and $people from that view. Same form action, field names and
    options as the classic page, which stays in the page (data-aform-classic) and is hidden here.
--}}
<section class="mu-only mu-ak mu-aform" data-mu-desk="assets-form" aria-label="Asset">
    <header class="mu-afm-head" style="--i: 0">
        <a class="mu-aform-back" href="{{ $a ? route('admin.assets.register.show', ['assetId' => $a->id]) : route('admin.assets.register') }}"><x-icon name="arrow-left" :size="14" /> <span>Asset register</span></a>
    </header>

    <form method="post" action="{{ $a ? route('admin.assets.register.update', ['assetId' => $a->id]) : route('admin.assets.register.store') }}" class="mu-aform-form" data-mu-asset-form>
        @csrf
        <article class="mu-ak-glass mu-lg mu-aform-sec" style="--i: 1">
            <h3><x-icon name="boxes" :size="18" /> <span>Identity</span></h3>
            <div class="mu-aform-grid">
                @unless ($a)
                    <label class="mu-ak-field"><span>Asset tag (empty = {{ $suggestedTag }})</span><input name="asset_tag" value="{{ old('asset_tag') }}" maxlength="64"></label>
                @endunless
                <label class="mu-ak-field"><span>Name</span><input name="name" value="{{ $v('name') }}" maxlength="190"></label>
                <label class="mu-ak-field"><span>Kind</span><select name="kind">@foreach (\App\Models\Assets\Asset::KINDS as $k => $l)<option value="{{ $k }}" @selected($v('kind', 'computer') === $k)>{{ $l }}</option>@endforeach</select></label>
                <label class="mu-ak-field"><span>Manufacturer</span><input name="manufacturer" value="{{ $v('manufacturer') }}" maxlength="190"></label>
                <label class="mu-ak-field"><span>Model</span><input name="model" value="{{ $v('model') }}" maxlength="190"></label>
                <label class="mu-ak-field"><span>Serial number</span><input name="serial_number" value="{{ $v('serial_number') }}" maxlength="190"></label>
                <label class="mu-ak-field"><span>Status</span><select name="status">@foreach (\App\Models\Assets\Asset::STATUSES as $k => $l)<option value="{{ $k }}" @selected($v('status', 'in_stock') === $k)>{{ $l }}</option>@endforeach</select></label>
                <label class="mu-ak-field"><span>Physical condition</span><select name="condition"><option value="">Not set</option>@foreach (\App\Models\Assets\Asset::CONDITIONS as $k => $l)<option value="{{ $k }}" @selected($v('condition') === $k)>{{ $l }}</option>@endforeach</select></label>
            </div>
        </article>

        <article class="mu-ak-glass mu-lg mu-aform-sec" style="--i: 2">
            <h3><x-icon name="user" :size="18" /> <span>Owner and location</span></h3>
            <div class="mu-aform-grid">
                <label class="mu-ak-field mu-aform-wide"><span>Assigned to (a person from the directory, or free text; empty = nobody)</span><input name="assigned_to" list="mu-asset-people" value="{{ old('assigned_to', $a?->assigned_label) }}" maxlength="190"></label>
                <datalist id="mu-asset-people">@foreach ($people as $p)<option value="{{ $p }}"></option>@endforeach</datalist>
                <label class="mu-ak-field"><span>Site</span><input name="site" value="{{ $v('site') }}" maxlength="120"></label>
                <label class="mu-ak-field"><span>Building</span><input name="building" value="{{ $v('building') }}" maxlength="120"></label>
                <label class="mu-ak-field"><span>Room</span><input name="room" value="{{ $v('room') }}" maxlength="120"></label>
            </div>
        </article>

        <article class="mu-ak-glass mu-lg mu-aform-sec" style="--i: 3">
            <h3><x-icon name="shield-check" :size="18" /> <span>Purchase and warranty</span></h3>
            <div class="mu-aform-grid">
                <label class="mu-ak-field"><span>Supplier</span><input name="supplier" value="{{ $v('supplier') }}" maxlength="190"></label>
                <label class="mu-ak-field"><span>Purchase date</span><input type="date" name="purchase_date" value="{{ $v('purchase_date') }}"></label>
                <label class="mu-ak-field"><span>Cost</span><input type="number" step="0.01" min="0" name="purchase_cost" value="{{ $v('purchase_cost') }}"></label>
                <label class="mu-ak-field"><span>Currency</span><input name="currency" value="{{ $v('currency') }}" maxlength="8"></label>
                <label class="mu-ak-field"><span>Invoice reference</span><input name="invoice_ref" value="{{ $v('invoice_ref') }}" maxlength="120"></label>
                <label class="mu-ak-field"><span>Warranty ends</span><input type="date" name="warranty_end" value="{{ $v('warranty_end') }}"></label>
                <label class="mu-ak-field"><span>Warranty provider</span><input name="warranty_provider" value="{{ $v('warranty_provider') }}" maxlength="190"></label>
            </div>
            <p class="mu-ak-sub">Warranty dates are entered by hand or imported from CSV. DMS does not look them up on manufacturer websites.</p>
        </article>

        <article class="mu-ak-glass mu-lg mu-aform-sec" style="--i: 4">
            <h3><x-icon name="file-text" :size="18" /> <span>Notes</span></h3>
            <label class="mu-ak-field"><textarea name="notes" rows="3" maxlength="5000" aria-label="Notes">{{ $v('notes') }}</textarea></label>
        </article>

        <div class="mu-aform-dock mu-lg" style="--i: 5">
            <a class="mu-ak-btn" href="{{ $a ? route('admin.assets.register.show', ['assetId' => $a->id]) : route('admin.assets.register') }}">Cancel</a>
            <button class="mu-ak-btn mu-ak-btn--primary" type="submit">Save</button>
        </div>
    </form>
</section>

<style>
    html[data-ui="modern"] [data-aform-classic] { display: none !important; }
    html[data-ui="modern"] .mu-aform { max-width: 900px; width: 100%; margin-inline: auto; }
    html[data-ui="modern"] .mu-aform > header { display: grid; gap: 8px; justify-items: start; }
    html[data-ui="modern"] .mu-aform-back { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-aform-form { display: grid; gap: 16px; }
    html[data-ui="modern"] .mu-aform-form > * { animation: mu-ak-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 80ms); }
    html[data-ui="modern"] .mu-aform-sec { display: grid; gap: 14px; border-radius: var(--lg-r-xl); padding: 22px 24px; }
    html[data-ui="modern"] .mu-aform-sec h3 { display: flex; align-items: center; gap: 9px; font-size: 19px; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"] .mu-aform-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 14px; }
    html[data-ui="modern"] .mu-aform-wide { grid-column: 1 / -1; }
    html[data-ui="modern"] .mu-aform-dock { position: sticky; bottom: 14px; background: rgba(20, 20, 26, .9) !important; z-index: 3; display: flex; justify-content: flex-end; gap: 10px; padding: 10px 14px; border-radius: 99px; }
    @media (max-width: 560px) { html[data-ui="modern"] .mu-aform-sec { padding: 18px; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-aform-form > * { animation: none !important; } }
</style>
