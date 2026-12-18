<x-assets.page title="Asset reports" description="Counts from register and inventory" help="Counts computed from the register and from agent inventory. Use them for audits and budgeting.">
    {{-- Modern view only: the report sheets (partials/modern-desk/asset-reports); they hide the classic blocks below. --}}
    @include('partials.modern-desk.asset-reports')
    <div class="space-y-5" data-reports-classic>
    <section class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" data-asset-report>
        <x-protection.metric label="Assets" :value="$summary['total']" :hint="$summary['managed'].' managed, '.$summary['unmanaged'].' unmanaged'" />
        @foreach (\App\Models\Assets\Asset::STATUSES as $k => $l)<x-protection.metric :label="$l" :value="$summary['by_status'][$k] ?? 0" />@endforeach
    </section>
    <section class="grid gap-4 lg:grid-cols-3">
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><h3 class="font-semibold text-slate-900">By kind</h3>
            <ul class="mt-2 text-sm">@foreach ($summary['by_kind'] as $k => $n)<li>{{ \App\Models\Assets\Asset::KINDS[$k] ?? $k }}: {{ $n }}</li>@endforeach</ul></div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-age-report><h3 class="font-semibold text-slate-900">By age (in service)</h3>
            <ul class="mt-2 text-sm">@forelse ($summary['age'] as $k => $n)<li>{{ $k }}: {{ $n }}</li>@empty<li class="text-slate-500">No assets in service.</li>@endforelse</ul></div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-warranty-report><h3 class="font-semibold text-slate-900">Warranty (in service)</h3>
            <ul class="mt-2 text-sm"><li>Valid: {{ $summary['warranty']['valid'] }}</li><li>Expired: {{ $summary['warranty']['expired'] }}</li><li>No end date recorded: {{ $summary['warranty']['unknown'] }}</li></ul></div>
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-license-report>
        <h3 class="font-semibold text-slate-900">Software license compliance</h3>
        <p class="text-sm text-slate-600">@foreach (['compliant', 'over', 'expiring', 'expired'] as $s){{ $s }}: {{ $licenceStatus[$s] ?? 0 }}@if (! $loop->last) | @endif @endforeach</p>
        <a class="mt-2 inline-block text-sm text-skyline underline" href="{{ route('admin.assets.licences') }}">Open licenses</a>
    </section>
    </div>
</x-assets.page>
