@props(['items', 'label' => 'Sections'])
{{-- In-page section tabs. items: list of ['label' => ..., 'url' => ..., 'active' => bool, 'icon' => optional icon name]. --}}
<nav class="ds-tabs" aria-label="{{ $label }}">
    @foreach ($items as $tab)
        <a href="{{ $tab['url'] }}" class="ds-tab {{ ! empty($tab['active']) ? 'is-active' : '' }}" @if (! empty($tab['active'])) aria-current="page" @endif>
            @if (! empty($tab['icon']))<x-icon :name="$tab['icon']" :size="16" />@endif
            <span>{{ $tab['label'] }}</span>
        </a>
    @endforeach
</nav>
