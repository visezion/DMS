{{--
    The one sidebar navigation. Rendered for the desktop sidebar AND the mobile drawer (the layout includes it twice), so the two
    can never differ. The list itself comes from App\Support\Navigation\AdminNavigation (one PHP definition, permission-filtered).

    Input: $navGroups (AdminNavigation::visible(...)).
    Groups are native <details> (collapsible without JavaScript); the group that holds the current page is open.
    data-mu-home: the page a dock icon opens in the Modern view (the group's home screen; App\Support\Navigation\ModernMenu).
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
                    <details class="ds-nav-group {{ $group['active'] ? 'has-active' : '' }}" data-nav-group="{{ $group['key'] }}" data-mu-home="{{ \App\Support\Navigation\ModernMenu::home($group) }}" {!! $group['data'] ?? '' !!} @if ($group['active']) open data-nav-active="1" @endif>
                        <summary class="ds-nav-summary">
                            <x-icon :name="$group['icon']" :size="16" />
                            <span class="ds-nav-label">{{ $group['label'] }}</span>
                            <x-icon name="chevron-down" :size="16" class="ds-nav-chevron" />
                        </summary>
                        <ul>
                            @php
                                $primaryItems = collect($group['items'])->reject(fn ($i) => ! empty($i['more']));
                                $moreItems = collect($group['items'])->filter(fn ($i) => ! empty($i['more']));
                            @endphp
                            @foreach ($primaryItems as $item)
                                @include('partials.admin-nav-item', ['item' => $item])
                            @endforeach
                            @if ($moreItems->isNotEmpty())
                                <li>
                                    <details class="ds-nav-more" @if ($moreItems->contains(fn ($i) => $i['active'])) open @endif data-nav-more="{{ $group['key'] }}">
                                        <summary class="ds-nav-more-summary"><span>More</span> <span class="ds-nav-tag">Legacy</span> <x-icon name="chevron-down" :size="14" class="ds-nav-chevron" /></summary>
                                        <ul>
                                            @foreach ($moreItems as $item)
                                                @include('partials.admin-nav-item', ['item' => $item, 'inMore' => true])
                                            @endforeach
                                        </ul>
                                    </details>
                                </li>
                            @endif
                        </ul>
                    </details>
                </li>
            @endif
        @endforeach
    </ul>
</nav>
