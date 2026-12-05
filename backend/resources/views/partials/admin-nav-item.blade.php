{{-- One sidebar item (and its sub-pages when active). Input: $item, optional $inMore (legacy items under "More" drop the Legacy tag, the group already says it). --}}
    <li>
        <a class="ds-nav-link {{ $item['active'] ? 'is-active' : '' }}" href="{{ route($item['route']) }}{{ $item['fragment'] ? '#'.$item['fragment'] : '' }}" @if ($item['active']) aria-current="page" @endif {!! $item['data'] ?? '' !!}>
            @if ($item['icon_raw'])
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="ds-icon" aria-hidden="true" focusable="false">{!! $item['icon_raw'] !!}</svg>
            @else
                <x-icon :name="$item['icon']" :size="16" />
            @endif
            <span class="ds-nav-text">{{ $item['label'] }}</span>
            @if ($item['badge'] && empty($inMore))
                <span class="ds-nav-tag">{{ $item['badge'] }}</span>
            @endif
        </a>
        @if ($item['active'] && count($item['children']) > 1)
            <ul class="ds-nav-sub">
                @foreach ($item['children'] as $child)
                    <li>
                        <a href="{{ route($child['route']) }}{{ $child['fragment'] ? '#'.$child['fragment'] : '' }}" class="{{ $child['active'] ? 'is-active' : '' }}" @if ($child['active']) aria-current="page" @endif {!! $child['data'] ?? '' !!}>{{ $child['label'] }}</a>
                    </li>
                @endforeach
            </ul>
        @endif
    </li>
