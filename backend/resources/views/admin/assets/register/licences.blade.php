@php $tone = ['compliant' => 'emerald', 'over' => 'rose', 'expired' => 'rose', 'expiring' => 'amber']; $label = ['compliant' => 'compliant', 'over' => 'more installs than seats', 'expired' => 'expired', 'expiring' => 'expiring soon']; @endphp
<x-assets.page title="Software and licenses" description="Installs versus licenses" help="Installed software comes from agent inventory (one count per device). A license record names the title to match, the seats you own and when it expires; compliance compares installs with seats.">
    {{-- Modern view only: the license wallet (partials/modern-desk/assets-licences); it hides the classic blocks marked data-alic-classic. --}}
    @include('partials.modern-desk.assets-kit')
    @include('partials.modern-desk.assets-licences')
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-license-compliance data-alic-classic>
        <h3 class="text-lg font-semibold text-slate-900">License compliance</h3>
        @if ($compliance->isEmpty())
            <x-protection.empty title="No licenses recorded">Add a license below to see how many devices have that software installed against the seats you hold.</x-protection.empty>
        @else
            <div class="mt-2 overflow-x-auto"><table class="pr-table w-full text-sm"><thead><tr><th>Software</th><th>Matches</th><th>Installed</th><th>Seats</th><th>Expires</th><th>License key</th><th>State</th>@if ($can['manage'])<th></th>@endif</tr></thead><tbody>
            @foreach ($compliance as $row)
                @php $l = $row['license']; @endphp
                <tr data-license-row data-license-state="{{ $row['status'] }}">
                    <td><span translate="no">{{ $l->name }}</span><div class="text-xs text-slate-500" translate="no">{{ $l->publisher }}</div></td>
                    <td><code>{{ $l->match_pattern }}</code></td>
                    <td>{{ $row['installed'] }}</td>
                    <td>{{ $row['seats'] }}@if ($row['over_by'] > 0) <span class="text-rose-700">(over by {{ $row['over_by'] }})</span>@endif</td>
                    <td>{{ $l->expires_at?->toDateString() }}</td>
                    <td>@if ($l->license_key !== null)<span>stored, ends in</span> <span translate="no">...{{ substr($l->license_key, -4) }}</span>@endif</td>
                    <td><x-protection.badge :tone="$tone[$row['status']] ?? 'slate'">{{ $label[$row['status']] ?? $row['status'] }}</x-protection.badge></td>
                    @if ($can['manage'])
                        <td>
                            <details><summary class="cursor-pointer text-xs text-skyline">Edit</summary>
                                <form method="post" action="{{ route('admin.assets.licences.update', ['licenseId' => $l->id]) }}" class="mt-2 grid gap-2 md:w-80">
                                    @csrf
                                    <input class="pr-field" name="name" value="{{ $l->name }}" required maxlength="190"><input class="pr-field" name="publisher" value="{{ $l->publisher }}" maxlength="190" placeholder="Publisher">
                                    <input class="pr-field" name="match_pattern" value="{{ $l->match_pattern }}" required maxlength="190"><input class="pr-field" type="number" name="seats" value="{{ $l->seats }}" min="0" required>
                                    <input class="pr-field" type="date" name="expires_at" value="{{ $l->expires_at?->toDateString() }}"><input class="pr-field" name="supplier" value="{{ $l->supplier }}" maxlength="190" placeholder="Supplier">
                                    <input class="pr-field" type="password" name="license_key" autocomplete="new-password" placeholder="New key (empty keeps the stored one)" maxlength="2000">
                                    <label class="text-xs"><input type="checkbox" name="clear_key" value="1"> Remove the stored key</label>
                                    <button class="pr-btn pr-btn-sm" type="submit">Save</button>
                                </form>
                                <form method="post" action="{{ route('admin.assets.licences.delete', ['licenseId' => $l->id]) }}" class="mt-1" onsubmit="return confirm('Delete this license record? The installed software stays.');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Delete</button></form>
                            </details>
                        </td>
                    @endif
                </tr>
            @endforeach
            </tbody></table></div>
        @endif
    </section>

    @if ($can['manage'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-alic-classic>
            <h3 class="text-lg font-semibold text-slate-900">Add a license</h3>
            <form method="post" action="{{ route('admin.assets.licences.store') }}" class="mt-3 grid gap-3 md:grid-cols-3" data-license-form>
                @csrf
                <label class="text-xs text-slate-600">Name<input class="@error('name') is-invalid @enderror pr-field w-full" name="name" value="{{ old('name') }}" required maxlength="190"><x-ui.field-error name="name" /></label>
                <label class="text-xs text-slate-600">Publisher<input class="@error('publisher') is-invalid @enderror pr-field w-full" name="publisher" value="{{ old('publisher') }}" maxlength="190"><x-ui.field-error name="publisher" /></label>
                <label class="text-xs text-slate-600">Installed title contains<input class="@error('match_pattern') is-invalid @enderror pr-field w-full" name="match_pattern" value="{{ old('match_pattern') }}" required maxlength="190" placeholder="for example: office 365"><x-ui.field-error name="match_pattern" /></label>
                <label class="text-xs text-slate-600">Seats<input class="@error('seats') is-invalid @enderror pr-field w-full" type="number" name="seats" value="{{ old('seats') }}" min="0" required><x-ui.field-error name="seats" /></label>
                <label class="text-xs text-slate-600">Expires<input class="@error('expires_at') is-invalid @enderror pr-field w-full" type="date" name="expires_at" value="{{ old('expires_at') }}"><x-ui.field-error name="expires_at" /></label>
                <label class="text-xs text-slate-600">Supplier<input class="@error('supplier') is-invalid @enderror pr-field w-full" name="supplier" value="{{ old('supplier') }}" maxlength="190"><x-ui.field-error name="supplier" /></label>
                <label class="text-xs text-slate-600">License key (stored encrypted, never shown in full again)<input class="@error('license_key') is-invalid @enderror pr-field w-full" type="password" name="license_key" autocomplete="new-password" maxlength="2000"><x-ui.field-error name="license_key" /></label>
                <label class="text-xs text-slate-600">Cost<input class="@error('cost') is-invalid @enderror pr-field w-full" type="number" step="0.01" min="0" name="cost" value="{{ old('cost') }}"><x-ui.field-error name="cost" /></label>
                <label class="text-xs text-slate-600">Invoice reference<input class="@error('invoice_ref') is-invalid @enderror pr-field w-full" name="invoice_ref" value="{{ old('invoice_ref') }}" maxlength="120"><x-ui.field-error name="invoice_ref" /></label>
                <div class="md:col-span-3"><button class="pr-btn" type="submit">Add license</button></div>
            </form>
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-installed-software data-alic-classic>
        <h3 class="text-lg font-semibold text-slate-900">Installed software</h3>
        <p class="text-xs text-slate-500">{{ $titleCount }} title(s) on {{ $devices }} device(s). Showing the {{ $titles->count() }} most installed.</p>
        <div class="mt-2 overflow-x-auto"><table class="pr-table w-full text-sm"><thead><tr><th>Title</th><th>Publisher</th><th>Devices</th><th>Versions</th></tr></thead><tbody>
            @foreach ($titles as $t)<tr><td>{{ $t['name'] }}</td><td>{{ $t['publisher'] }}</td><td>{{ $t['installs'] }}</td><td class="text-xs">{{ implode(', ', array_slice($t['versions'], 0, 4)) }}{{ count($t['versions']) > 4 ? ' ...' : '' }}</td></tr>@endforeach
        </tbody></table></div>
    </section>
</x-assets.page>
