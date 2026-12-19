<x-admin-layout title="Imaging readiness" heading="Imaging">
    <div class="space-y-5" data-img-page data-imaging-readiness>
        @include('admin.imaging.partials.subnav', ['title' => 'Imaging readiness', 'description' => 'What still keeps Imaging a pilot', 'icon' => 'shield-check'])

        @include('admin.imaging.partials.modern-readiness')

        <div class="space-y-5" data-img-classic>
        <x-ui.hero :tone="$met === count($criteria) ? 'success' : 'warning'" icon="shield-check" data-readiness-summary>
            <x-slot:aside><div class="flex justify-center md:justify-end"><x-ui.progress :ring="true" :value="$met" :max="max(1, count($criteria))" label="Criteria met" :size="96" :tone="$met === count($criteria) ? 'success' : null" /></div></x-slot:aside>
            <p class="text-base font-semibold">{{ $met }} of {{ count($criteria) }} criteria met.</p>
            <p class="mt-1 text-sm">{{ $met === count($criteria) ? 'Every criterion holds. Review the evidence, then decide whether to use Imaging outside the pilot.' : 'Imaging stays a pilot. Use it on lab PCs whose contents may be replaced (take a VM snapshot first) until every line below holds.' }}</p>
        </x-ui.hero>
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
    </div>
</x-admin-layout>
