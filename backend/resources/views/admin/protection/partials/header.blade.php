<x-ui.page-header :title="$title" :description="$description" :help="$help ?? null" icon="shield-check" :eyebrow="$eyebrow">
    @isset($actions){{ $actions }}@endisset
</x-ui.page-header>

@php $activeGroup = \App\Support\Protection\Navigation::activeItem(); @endphp
<x-ui.tabs label="Workstation Protection sections" :items="collect(\App\Support\Protection\Navigation::items())->map(fn ($item) => ['label' => $item['label'], 'url' => route($item['route']), 'active' => \App\Support\Protection\Navigation::isActive($item)])->all()" />
@if ($activeGroup && count($activeGroup['children']) > 1)
    <nav class="ds-subtabs" aria-label="{{ $activeGroup['label'] }} pages">
        @foreach ($activeGroup['children'] as $child)
            @php $childActive = $child['patterns'] !== [] && request()->routeIs(...$child['patterns']); @endphp
            <a href="{{ \App\Support\Protection\Navigation::url($child) }}" class="{{ $childActive ? 'is-active' : '' }}" @if ($childActive) aria-current="page" @endif>{{ $child['label'] }}</a>
        @endforeach
    </nav>
@endif
