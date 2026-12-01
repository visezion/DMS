{{--
    Workstation Protection section of the sidebar (desktop and mobile share it; $mobile only changes the padding).
    Included by components/admin-layout.blade.php for users who hold protection.view.
--}}
@php
    $mobile = $mobile ?? false;
    $pad = $mobile ? 'py-2' : 'py-1.5';
    $sectionActive = \App\Support\Protection\Navigation::sectionActive();
@endphp
<details class="{{ $mobile ? 'pt-1' : 'pt-2' }} group" {{ $sectionActive ? 'open' : '' }} data-protection-nav>
    <summary class="list-none cursor-pointer rounded-lg px-3 {{ $pad }} flex items-center justify-between {{ $sectionActive ? 'bg-skyline text-white' : 'text-slate-700 hover:bg-white' }}">
        <span>{{ \App\Support\Protection\Navigation::SECTION_LABEL }}</span>
        <span class="expand-indicator text-xs"></span>
    </summary>
    <div class="mt-3 pl-2 space-y-2">
        @foreach (\App\Support\Protection\Navigation::items() as $item)
            @php $active = \App\Support\Protection\Navigation::isActive($item); @endphp
            <a class="nav-link flex items-center gap-2 rounded-lg px-3 {{ $pad }} {{ $active ? 'bg-skyline text-white' : 'text-slate-700 hover:bg-white' }}" href="{{ route($item['route']) }}" data-iconized="1">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="h-4 w-4" aria-hidden="true">{!! $item['icon'] !!}</svg>
                <span>{{ $item['label'] }}</span>
            </a>
            @if ($active && count($item['children']) > 1)
                <div class="ml-6 space-y-1 border-l border-slate-200 pl-3">
                    @foreach ($item['children'] as $child)
                        @php $childActive = $child['patterns'] !== [] && request()->routeIs(...$child['patterns']); @endphp
                        <a class="block rounded-md px-2 py-1 text-sm {{ $childActive ? 'font-semibold text-slate-900' : 'text-slate-600 hover:text-slate-900' }}" href="{{ \App\Support\Protection\Navigation::url($child) }}">{{ $child['label'] }}</a>
                    @endforeach
                </div>
            @endif
        @endforeach
    </div>
</details>
