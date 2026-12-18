<x-protection.page title="Native Protection readiness" description="What still keeps it experimental" help="Evidence from this installation's own records: protected PCs, conversions, freeze/thaw cycles, a tested way back, HTTPS and time in use. DMS Native Protection stays experimental until every line holds; a person then decides to remove the label.">
    @include('partials.modern-desk.protection-readiness')
    <section data-x-classic-rd class="rounded-2xl border {{ $met === count($criteria) ? 'border-emerald-300 bg-emerald-50' : 'border-amber-300 bg-amber-50' }} p-5 text-sm" data-readiness-summary>
        <p class="text-base font-semibold">{{ $met }} of {{ count($criteria) }} criteria met.</p>
        <p class="mt-1">{{ $met === count($criteria) ? 'Every criterion holds. Review the evidence, then decide whether to remove the "experimental" label.' : 'DMS Native Protection stays experimental. Test on spare lab PCs with a full disk backup until every line below holds.' }}</p>
    </section>
    <section data-x-classic-rd class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <ol class="space-y-3">
            @foreach ($criteria as $c)
                <li class="flex items-start gap-3" data-readiness-criterion="{{ $c['key'] }}" data-ok="{{ $c['ok'] ? '1' : '0' }}">
                    <span class="mt-0.5 inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $c['ok'] ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-900' }}">{{ $c['ok'] ? 'Met' : 'Not yet' }}</span>
                    <div><p class="font-medium text-slate-900">{{ $c['label'] }}</p><p class="text-xs text-slate-600">{{ $c['evidence'] }}</p></div>
                </li>
            @endforeach
        </ol>
    </section>
</x-protection.page>
