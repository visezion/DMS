@php $a = $asset; $v = fn ($f, $d = '') => old($f, $a?->{$f} instanceof \Carbon\CarbonInterface ? $a->{$f}->toDateString() : ($a?->{$f} ?? $d)); @endphp
<x-assets.page :title="$a ? 'Edit asset' : 'Add asset'" :description="$a ? 'Change the details of this asset' : 'Register equipment without an agent'" help="Equipment that has no agent (monitors, printers, projectors, network gear) is registered here. Fields of a managed computer that the agent reports are filled in automatically; if you change one by hand your value is kept.">
    {{-- Modern view only: the intake sheet (partials/modern-desk/assets-form); it hides the classic form marked data-aform-classic. --}}
    @include('partials.modern-desk.assets-kit')
    @include('partials.modern-desk.assets-form')
    <form method="post" action="{{ $a ? route('admin.assets.register.update', ['assetId' => $a->id]) : route('admin.assets.register.store') }}" class="space-y-5" data-asset-form data-aform-classic>
        @csrf
        <section class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm md:grid-cols-3">
            <h3 class="text-lg font-semibold text-slate-900 md:col-span-3">Identity</h3>
            @unless ($a)
                <label class="text-xs text-slate-600">Asset tag (empty = {{ $suggestedTag }})<input class="pr-field w-full" name="asset_tag" value="{{ old('asset_tag') }}" maxlength="64"></label>
            @endunless
            <label class="text-xs text-slate-600">Name<input class="pr-field w-full" name="name" value="{{ $v('name') }}" maxlength="190"></label>
            <label class="text-xs text-slate-600">Kind<select name="kind" class="pr-field w-full">@foreach (\App\Models\Assets\Asset::KINDS as $k => $l)<option value="{{ $k }}" @selected($v('kind', 'computer') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label class="text-xs text-slate-600">Manufacturer<input class="pr-field w-full" name="manufacturer" value="{{ $v('manufacturer') }}" maxlength="190"></label>
            <label class="text-xs text-slate-600">Model<input class="pr-field w-full" name="model" value="{{ $v('model') }}" maxlength="190"></label>
            <label class="text-xs text-slate-600">Serial number<input class="pr-field w-full" name="serial_number" value="{{ $v('serial_number') }}" maxlength="190"></label>
            <label class="text-xs text-slate-600">Status<select name="status" class="pr-field w-full">@foreach (\App\Models\Assets\Asset::STATUSES as $k => $l)<option value="{{ $k }}" @selected($v('status', 'in_stock') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label class="text-xs text-slate-600">Physical condition<select name="condition" class="pr-field w-full"><option value="">Not set</option>@foreach (\App\Models\Assets\Asset::CONDITIONS as $k => $l)<option value="{{ $k }}" @selected($v('condition') === $k)>{{ $l }}</option>@endforeach</select></label>
        </section>
        <section class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm md:grid-cols-3">
            <h3 class="text-lg font-semibold text-slate-900 md:col-span-3">Owner and location</h3>
            <label class="text-xs text-slate-600 md:col-span-3">Assigned to (a person from the directory, or free text; empty = nobody)
                <input class="pr-field w-full" name="assigned_to" list="asset-people" value="{{ old('assigned_to', $a?->assigned_label) }}" maxlength="190">
            </label>
            <datalist id="asset-people">@foreach ($people as $p)<option value="{{ $p }}"></option>@endforeach</datalist>
            <label class="text-xs text-slate-600">Site<input class="pr-field w-full" name="site" value="{{ $v('site') }}" maxlength="120"></label>
            <label class="text-xs text-slate-600">Building<input class="pr-field w-full" name="building" value="{{ $v('building') }}" maxlength="120"></label>
            <label class="text-xs text-slate-600">Room<input class="pr-field w-full" name="room" value="{{ $v('room') }}" maxlength="120"></label>
        </section>
        <section class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm md:grid-cols-3">
            <h3 class="text-lg font-semibold text-slate-900 md:col-span-3">Purchase and warranty</h3>
            <label class="text-xs text-slate-600">Supplier<input class="pr-field w-full" name="supplier" value="{{ $v('supplier') }}" maxlength="190"></label>
            <label class="text-xs text-slate-600">Purchase date<input class="pr-field w-full" type="date" name="purchase_date" value="{{ $v('purchase_date') }}"></label>
            <label class="text-xs text-slate-600">Cost<input class="pr-field w-full" type="number" step="0.01" min="0" name="purchase_cost" value="{{ $v('purchase_cost') }}"></label>
            <label class="text-xs text-slate-600">Currency<input class="pr-field w-full" name="currency" value="{{ $v('currency') }}" maxlength="8"></label>
            <label class="text-xs text-slate-600">Invoice reference<input class="pr-field w-full" name="invoice_ref" value="{{ $v('invoice_ref') }}" maxlength="120"></label>
            <label class="text-xs text-slate-600">Warranty ends<input class="pr-field w-full" type="date" name="warranty_end" value="{{ $v('warranty_end') }}"></label>
            <label class="text-xs text-slate-600">Warranty provider<input class="pr-field w-full" name="warranty_provider" value="{{ $v('warranty_provider') }}" maxlength="190"></label>
            <p class="text-xs text-slate-500 md:col-span-3">Warranty dates are entered by hand or imported from CSV. DMS does not look them up on manufacturer websites.</p>
        </section>
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <label class="text-xs text-slate-600">Notes<textarea class="pr-field w-full" name="notes" rows="3" maxlength="5000">{{ $v('notes') }}</textarea></label>
            <div class="mt-3 flex gap-2"><button class="pr-btn" type="submit">Save</button><a class="pr-btn pr-btn-secondary" href="{{ $a ? route('admin.assets.register.show', ['assetId' => $a->id]) : route('admin.assets.register') }}">Cancel</a></div>
        </section>
    </form>
</x-assets.page>
