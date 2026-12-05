{{--
    Pager of the Workstation Protection lists: $paginator->links('admin.protection.partials.pagination').
    The default Laravel pager is styled with responsive utility classes (sm:hidden, sm:flex-1, ...) that the Tailwind build does
    not generate, because its view lives in vendor/. Left as it is, the phone layout and the desktop layout are both shown at
    once and run into each other. This one uses only the protection button styles.
--}}
@if ($paginator->hasPages())
    <nav role="navigation" aria-label="Pagination" class="flex flex-wrap items-center justify-between gap-3" data-pr-pager>
        <p class="text-xs text-slate-500">Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}</p>
        <div class="flex flex-wrap items-center gap-2">
            @if ($paginator->onFirstPage())
                <button type="button" class="pr-btn pr-btn-secondary pr-btn-sm" disabled>Previous</button>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="pr-btn pr-btn-secondary pr-btn-sm">Previous</a>
            @endif

            @foreach ($elements as $element)
                @if (is_string($element))
                    <span class="px-1 text-xs text-slate-400" aria-hidden="true">{{ $element }}</span>
                @endif
                @if (is_array($element))
                    @foreach ($element as $page => $url)
                        @if ($page == $paginator->currentPage())
                            <span class="pr-btn pr-btn-primary pr-btn-sm" aria-current="page">{{ $page }}</span>
                        @else
                            <a href="{{ $url }}" class="pr-btn pr-btn-secondary pr-btn-sm" aria-label="Go to page {{ $page }}">{{ $page }}</a>
                        @endif
                    @endforeach
                @endif
            @endforeach

            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="pr-btn pr-btn-secondary pr-btn-sm">Next</a>
            @else
                <button type="button" class="pr-btn pr-btn-secondary pr-btn-sm" disabled>Next</button>
            @endif
        </div>
    </nav>
@endif
