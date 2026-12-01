{{--
    The one sidebar navigation. Rendered for the desktop sidebar AND the mobile drawer (the layout includes it twice), so the two
    can never differ. The list itself comes from App\Support\Navigation\AdminNavigation (one PHP definition, permission-filtered).

    Input: $navGroups (AdminNavigation::visible(...)).
    Groups are native <details> (collapsible without JavaScript); the group that holds the current page is open.
--}}
<nav class="ds-nav" aria-label="Main navigation">
    <ul>
        @foreach ($navGroups as $group)
            @if (! empty($group['flat']))
                @foreach ($group['items'] as $item)
                    <li>
                        <a class="ds-nav-link {{ $item['active'] ? 'is-active' : '' }}" href="{{ route($item['route']) }}" @if ($item['active']) aria-current="page" @endif {!! $item['data'] ?? '' !!}>
                            <x-icon :name="$item['icon']" :size="16" />
                            <span class="ds-nav-text">{{ $item['label'] }}</span>
                        </a>
                    </li>
                @endforeach
            @else
                <li>
                    <details class="ds-nav-group {{ $group['active'] ? 'has-active' : '' }}" data-nav-group="{{ $group['key'] }}" {!! $group['data'] ?? '' !!} @if ($group['active']) open data-nav-active="1" @endif>
                        <summary class="ds-nav-summary">
                            <x-icon :name="$group['icon']" :size="16" />
                            <span class="ds-nav-label">{{ $group['label'] }}</span>
                            <x-icon name="chevron-down" :size="16" class="ds-nav-chevron" />
                        </summary>
                        <ul>
                            @foreach ($group['items'] as $item)
                                <li>
                                    <a class="ds-nav-link {{ $item['active'] ? 'is-active' : '' }}" href="{{ route($item['route']) }}{{ $item['fragment'] ? '#'.$item['fragment'] : '' }}" @if ($item['active']) aria-current="page" @endif {!! $item['data'] ?? '' !!}>
                                        @if ($item['icon_raw'])
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="ds-icon" aria-hidden="true" focusable="false">{!! $item['icon_raw'] !!}</svg>
                                        @else
                                            <x-icon :name="$item['icon']" :size="16" />
                                        @endif
                                        <span class="ds-nav-text">{{ $item['label'] }}</span>
                                        @if ($item['badge'])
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
                            @endforeach
                        </ul>
                    </details>
                </li>
            @endif
        @endforeach
    </ul>
</nav>
