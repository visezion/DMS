<x-admin-layout title="All settings" heading="All settings">
    {{-- Modern view: the System Preferences desk (tiles, search, account card); the classic list below is hidden only when every entry is a tile. --}}
    @include('partials.modern-desk.settings')
    <x-ui.page-header title="All settings" description="Every settings page" help="Every settings screen of every module, grouped by what you want to do. You only see the pages you may open." icon="settings" eyebrow="Settings">
        <x-ui.button variant="secondary" icon="search" type="button" data-cmdk-open>Search</x-ui.button>
    </x-ui.page-header>

    @if (count($categories) === 0)
        <x-ui.empty title="Nothing to configure with your permissions" text="Ask an administrator for a role that includes settings access." icon="lock-keyhole" />
    @else
        @php $hubPages = collect($categories)->sum(fn ($c) => count($c['entries'])); @endphp
        <section class="ds-stats">
            <x-ui.stat label="Categories" :value="count($categories)" icon="layout-grid" />
            <x-ui.stat label="Settings pages you can open" :value="$hubPages" icon="settings" tone="info" />
        </section>

        <div class="hub-filter">
            <label class="sr-only" for="hub-filter">Filter settings</label>
            <input id="hub-filter" type="search" class="ds-input" placeholder="Filter settings on this page" autocomplete="off" data-hub-filter>
        </div>

        <div class="hub-grid" data-settings-hub>
            @foreach ($categories as $category)
                <x-ui.card :title="$category['title']" :description="$category['description']" :icon="$category['icon']" class="hub-card" data-hub-category="{{ $category['key'] }}">
                    @if ($category['entries'] === [])
                        <p class="hub-pending" data-hub-pending>{{ $category['pending'] }}</p>
                    @else
                        <ul>
                            @foreach ($category['entries'] as $entry)
                                <li data-hub-entry data-hub-text="{{ strtolower($entry['label'].' '.$entry['description'].' '.$entry['keywords']) }}">
                                    <a class="hub-link" href="{{ $entry['url'] }}">
                                        <x-icon :name="$entry['icon']" :size="16" />
                                        <span><strong>{{ $entry['label'] }}</strong><span class="hub-desc">{{ $entry['description'] }}</span></span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
            @endforeach
        </div>
        <div id="hub-none" hidden><x-ui.empty icon="search" title="No setting matches that filter" text="Try a shorter word, or clear the filter." /></div>

        <script>
            (function () {
                var box = document.querySelector('[data-hub-filter]');
                if (!box) { return; }
                box.addEventListener('input', function () {
                    var q = box.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
                    var any = false;
                    document.querySelectorAll('[data-hub-category]').forEach(function (card) {
                        var visible = 0;
                        card.querySelectorAll('[data-hub-entry]').forEach(function (li) {
                            var text = li.getAttribute('data-hub-text');
                            var ok = q.every(function (t) { return text.indexOf(t) >= 0; });
                            li.hidden = !ok;
                            if (ok) { visible++; }
                        });
                        // While filtering, a card without a matching entry (also one with no entries yet) is hidden; inline style
                        // because the card's own display rule beats the hidden attribute.
                        var show = q.length === 0 || visible > 0;
                        card.style.display = show ? '' : 'none';
                        if (show && visible > 0) { any = true; }
                    });
                    document.getElementById('hub-none').hidden = any || q.length === 0;
                });
            })();
        </script>
    @endif
</x-admin-layout>
