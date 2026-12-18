<x-assets.page title="Replacement planning" description="Computers due for replacement" help="Lists computers that meet the thresholds you set. DMS ships with no thresholds: a rule you leave empty is not applied. Assets without the needed data are marked unknown instead of being guessed.">
    {{-- Modern view only: the forecast board (partials/modern-desk/assets-planning); it hides the classic sections marked data-apl-classic. --}}
    @include('partials.modern-desk.assets-kit')
    @include('partials.modern-desk.assets-planning')
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-apl-classic>
        <h3 class="text-lg font-semibold text-slate-900">Thresholds</h3>
        @if ($can['manage'])
            <form method="post" action="{{ route('admin.assets.planning.save') }}" class="mt-3 grid gap-3 md:grid-cols-3" data-planning-form>
                @csrf
                <label class="text-xs text-slate-600">Older than (years)<input class="@error('max_age_years') is-invalid @enderror pr-field w-full" type="number" step="0.5" min="0" name="max_age_years" value="{{ old('max_age_years', $thresholds['max_age_years']) }}"><x-ui.field-error name="max_age_years" /></label>
                <label class="text-xs text-slate-600">Warranty ends within (days)<input class="@error('warranty_within_days') is-invalid @enderror pr-field w-full" type="number" min="0" name="warranty_within_days" value="{{ old('warranty_within_days', $thresholds['warranty_within_days']) }}"><x-ui.field-error name="warranty_within_days" /></label>
                <label class="text-xs text-slate-600">Less RAM than (GB)<input class="@error('min_ram_gb') is-invalid @enderror pr-field w-full" type="number" min="0" name="min_ram_gb" value="{{ old('min_ram_gb', $thresholds['min_ram_gb']) }}"><x-ui.field-error name="min_ram_gb" /></label>
                <label class="text-xs text-slate-600">Less disk than (GB)<input class="@error('min_disk_gb') is-invalid @enderror pr-field w-full" type="number" min="0" name="min_disk_gb" value="{{ old('min_disk_gb', $thresholds['min_disk_gb']) }}"><x-ui.field-error name="min_disk_gb" /></label>
                <label class="text-xs text-slate-600">License expiry warning (days)<input class="@error('license_warn_days') is-invalid @enderror pr-field w-full" type="number" min="0" name="license_warn_days" value="{{ old('license_warn_days', $thresholds['license_warn_days']) }}"><x-ui.field-error name="license_warn_days" /></label>
                <label class="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="flag_expired_warranty" value="1" @checked($thresholds['flag_expired_warranty'])> Flag warranties that already ended</label>
                <div class="md:col-span-3"><button class="pr-btn" type="submit">Save thresholds</button></div>
            </form>
        @else
            <p class="mt-2 text-sm text-slate-600">Only people with the Manage assets permission can change thresholds.</p>
        @endif
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-replacement-plan data-apl-classic>
        @php $flagged = $plan->filter(fn ($p) => $p['reasons'] !== []); $unknown = $plan->filter(fn ($p) => $p['reasons'] === [] && $p['unknown'] !== []); @endphp
        <h3 class="text-lg font-semibold text-slate-900">Candidates ({{ $flagged->count() }})</h3>
        @if ($flagged->isEmpty())
            <x-protection.empty title="Nothing meets the thresholds">Set at least one threshold above, or no computer is affected by the ones set.</x-protection.empty>
        @else
            <div class="mt-2 overflow-x-auto"><table class="pr-table w-full text-sm"><thead><tr><th>Asset</th><th>Assigned to</th><th>Why</th></tr></thead><tbody>
                @foreach ($flagged as $p)<tr data-plan-row><td><a class="text-skyline underline" href="{{ route('admin.assets.register.show', ['assetId' => $p['asset']->id]) }}"><span translate="no">{{ $p['asset']->asset_tag }}</span></a> <span translate="no">{{ $p['asset']->name }}</span></td><td translate="no">{{ $p['asset']->assigned_label }}</td><td>@foreach ($p['reasons'] as $reason)<span>{{ $reason }}</span>@unless ($loop->last); @endunless @endforeach</td></tr>@endforeach
            </tbody></table></div>
        @endif
        @if ($unknown->isNotEmpty())
            <h3 class="mt-5 text-base font-semibold text-slate-900">Cannot be judged yet ({{ $unknown->count() }})</h3>
            <ul class="mt-1 list-disc pl-5 text-sm text-slate-600">@foreach ($unknown->take(100) as $p)<li><span translate="no">{{ $p['asset']->asset_tag }}</span> <span translate="no">{{ $p['asset']->name }}</span>: <span>missing</span> @foreach ($p['unknown'] as $missing)<span>{{ $missing }}</span>@unless ($loop->last), @endunless @endforeach</li>@endforeach</ul>
        @endif
    </section>
</x-assets.page>
