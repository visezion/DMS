<x-admin-layout title="Imaging readiness" heading="Imaging">
    <div class="space-y-5" data-imaging-readiness>
        @include('admin.imaging.partials.subnav', ['title' => 'Imaging readiness', 'description' => 'What still keeps Imaging a pilot', 'icon' => 'shield-check'])

        <section class="rounded-2xl border {{ $met === count($criteria) ? 'border-emerald-300 bg-emerald-50' : 'border-amber-300 bg-amber-50' }} p-5 text-sm" data-readiness-summary>
            <p class="text-base font-semibold">{{ $met }} of {{ count($criteria) }} criteria met.</p>
            <p class="mt-1">{{ $met === count($criteria) ? 'Every criterion holds. Review the evidence, then decide whether to use Imaging outside the pilot.' : 'Imaging stays a pilot. Use it on lab PCs whose contents may be replaced (take a VM snapshot first) until every line below holds.' }}</p>
        </section>
        <x-ui.card title="Criteria" icon="list-checks">
            <ol class="space-y-3">
                @foreach ($criteria as $c)
                    <li class="flex items-start gap-3" data-readiness-criterion="{{ $c['key'] }}" data-ok="{{ $c['ok'] ? '1' : '0' }}">
                        <x-ui.badge :tone="$c['ok'] ? 'success' : 'warning'">{{ $c['ok'] ? 'Met' : 'Not yet' }}</x-ui.badge>
                        <div><p class="font-medium">{{ $c['label'] }}</p><p class="text-xs text-slate-600">{{ $c['evidence'] }}</p></div>
                    </li>
                @endforeach
            </ol>
        </x-ui.card>
    </div>
</x-admin-layout>
