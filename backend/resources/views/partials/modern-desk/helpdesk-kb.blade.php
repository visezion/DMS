{{--
    Modern view, Helpdesk knowledge base: "The library". Articles stand as books on shelves, one shelf per category: a light spine, the title, a
    two-line excerpt, a Draft mark for editors. Included by admin/helpdesk/kb-index.blade.php, so it reads that view's $articles (one paginated page,
    already limited to published articles for people who cannot manage) and $manage. Each book is a link to the same article route as the classic
    list; the search form, the New article button and the page links stay the classic ones. Article text is user content and is always escaped.
    Shown only in the modern view (.mu-only); it replaces the classic list (data-kb-list).
--}}
@php
    $kbShelves = $articles->getCollection()->groupBy(fn ($a) => trim((string) $a->category) === '' ? '' : (string) $a->category)->sortKeys();
    $kbExcerpt = fn ($a) => \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', preg_replace('/[#*`>_\[\]\(\)!-]+/u', ' ', (string) $a->body_markdown))), 110);
@endphp
<div class="mu-only hd-lib" data-mu-desk="helpdesk-kb" aria-label="Knowledge base">
    @foreach ($kbShelves as $kbCategory => $kbBooks)
        <section class="hd-shelf" style="--s: {{ $loop->index }}">
            <h3 class="hd-shelf__name">@if ($kbCategory === '')<span>Uncategorized</span>@else<span translate="no">{{ $kbCategory }}</span>@endif <em translate="no">{{ $kbBooks->count() }}</em></h3>
            <div class="hd-shelf__books">
                @foreach ($kbBooks as $kbBook)
                    <a class="hd-book" href="{{ route('admin.helpdesk.kb.show', ['slug' => $kbBook->slug]) }}" style="--b: {{ $loop->index }}">
                        <span class="hd-book__spine" aria-hidden="true"></span>
                        <span class="hd-book__title" translate="no">{{ $kbBook->title }}</span>
                        <span class="hd-book__excerpt" translate="no">{{ $kbExcerpt($kbBook) }}</span>
                        @if ($kbBook->status !== 'published')<span class="hd-book__draft"><i aria-hidden="true"></i><span>Draft</span></span>@endif
                    </a>
                @endforeach
            </div>
        </section>
    @endforeach
</div>

<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-lib.mu-only { display: grid !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-kb-list] { display: none !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-list] ~ .mt-3 { margin-top: 18px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-lib { display: grid; gap: 26px; margin-top: 18px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-shelf { display: grid; gap: 12px; animation: hd-shelf-in .6s var(--lg-spring) backwards; animation-delay: calc(var(--s, 0) * 70ms); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-shelf__name { display: flex; align-items: baseline; gap: 10px; margin: 0; padding: 0 6px; font-size: 22px; font-weight: 700; letter-spacing: -.02em; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-shelf__name em { font-style: normal; font-size: 13px; font-weight: 600; color: var(--lg-text-3); padding: 2px 10px; border-radius: 999px; background: var(--lg-control); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-shelf__books { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 14px; padding: 16px 16px 20px; border-radius: var(--lg-r-xl);
        background: rgba(255, 255, 255, .05); border: 1px solid var(--lg-sep); box-shadow: inset 0 -10px 0 -6px rgba(255, 255, 255, .14); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-book { position: relative; isolation: isolate; display: grid; align-content: start; gap: 8px; min-height: 150px; padding: 18px 18px 16px 30px; border-radius: 6px 20px 20px 6px; overflow: hidden;
        background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow);
        color: var(--lg-text) !important; text-decoration: none !important; transition: transform .35s var(--lg-spring), box-shadow .3s ease; animation: hd-shelf-in .55s var(--lg-spring) backwards; animation-delay: calc(var(--b, 0) * 45ms + 120ms); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-book:hover { transform: translateY(-6px) rotate(-.6deg); box-shadow: var(--lg-edge), 0 26px 50px rgba(0, 0, 0, .42); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-book:active { transform: scale(.97); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-book:focus-visible { outline: 2px solid #fff; outline-offset: 3px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-book__spine { position: absolute; inset: 0 auto 0 0; width: 14px; background: linear-gradient(90deg, #f4f4f5, #a1a1aa); box-shadow: 2px 0 8px rgba(0, 0, 0, .3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-book__title { font-size: 17px; font-weight: 700; letter-spacing: -.015em; line-height: 1.25; overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-book__excerpt { font-size: 13.5px; line-height: 1.45; color: var(--lg-text-2); display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-book__draft { display: inline-flex; align-items: center; gap: 7px; align-self: end; justify-self: start; margin-top: 2px; padding: 4px 12px; border-radius: 999px; font-size: 12px; font-weight: 650; background: var(--lg-control); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-book__draft i { width: 8px; height: 8px; border-radius: 50%; background: var(--lg-warn); }
    @keyframes hd-shelf-in { from { opacity: 0; transform: translateY(16px); } to { opacity: 1; transform: none; } }
    @media (max-width: 640px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-shelf__books { grid-template-columns: 1fr; padding: 12px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.hd-shelf, .hd-book) { animation: none !important; transition: none !important; }
    }
</style>
