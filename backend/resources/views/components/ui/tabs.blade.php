@props(['items', 'label' => 'Sections', 'tablist' => false])
{{-- In-page section tabs. items: list of ['label' => ..., 'url' => ..., 'active' => bool, 'icon' => optional icon name]. --}}
{{-- tablist: the tabs switch panels of this page (links to #id sections): they get the tablist/tab roles and aria-controls. --}}
<nav class="ds-tabs" aria-label="{{ $label }}" data-ds-tabs @if ($tablist) role="tablist" @endif>
    @foreach ($items as $tab)
        @php $panelId = $tablist ? ltrim((string) $tab['url'], '#') : ''; @endphp
        <a href="{{ $tab['url'] }}" class="ds-tab {{ ! empty($tab['active']) ? 'is-active' : '' }}" @if (! empty($tab['active'])) aria-current="page" @endif
            @if ($tablist) role="tab" id="tab-{{ $panelId }}" aria-controls="{{ $panelId }}" aria-selected="{{ $loop->first || ! empty($tab['active']) ? 'true' : 'false' }}" @endif>
            @if (! empty($tab['icon']))<x-icon :name="$tab['icon']" :size="16" />@endif
            <span>{{ $tab['label'] }}</span>
        </a>
    @endforeach
</nav>
@once
    <script>
        // A tab bar wider than the screen scrolls sideways: fade the edge that has more tabs and bring the active tab into view.
        (function () {
            function mark(bar) {
                var max = bar.scrollWidth - bar.clientWidth;
                bar.classList.toggle('has-more-end', max > 2 && bar.scrollLeft < max - 2);
                bar.classList.toggle('has-more-start', bar.scrollLeft > 2);
            }
            function init() {
                document.querySelectorAll('[data-ds-tabs]').forEach(function (bar) {
                    var active = bar.querySelector('.is-active');
                    if (active && bar.scrollWidth > bar.clientWidth) {
                        bar.scrollLeft = Math.max(0, active.offsetLeft - (bar.clientWidth - active.offsetWidth) / 2);
                    }
                    mark(bar);
                    bar.addEventListener('scroll', function () { mark(bar); }, { passive: true });
                });
                window.addEventListener('resize', function () { document.querySelectorAll('[data-ds-tabs]').forEach(mark); });
            }
            if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
        })();
    </script>
@endonce
