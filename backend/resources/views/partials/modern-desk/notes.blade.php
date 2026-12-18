{{--
    Modern view, Admin Notes: "The Notebook". A hardbound notebook lying on the desk: contents on the left page, the open note written on the right
    page, pinned notes as tab dividers on the edge. Included by admin/notes.blade.php, so it reads that view's $notes (paginated, newest and pinned
    first) and $searchQuery. It posts to the same routes as the classic page (admin.notes.create / update / delete) with the same field names
    (title, body, is_pinned), so every check stays in NoteController. Note text is user content and is always escaped. Shown only in the modern
    view (.mu-only); there it replaces the classic header, number cards and board (data-notes-classic).
--}}
@php
    $mnNotes = $notes->getCollection()->values();
    $mnPinned = $mnNotes->where('is_pinned', true)->values();
    $mnFrom = (string) old('nb_from', '');
    $mnActive = ($mnFrom === 'new' || $mnNotes->isEmpty()) ? 'new' : ($mnNotes->contains('id', $mnFrom) ? $mnFrom : (string) $mnNotes->first()->id);
    $mnLocale = app()->getLocale();
    $mnDeleteText = app(\App\Support\UiTextLocalizer::class)->translatePlain('Delete this note?', $mnLocale)['text'];
    $mnTabColors = ['#3f3f46', '#52525b', '#46464d', '#5a5a62', '#3a3a40', '#4b4b53'];
@endphp

<section class="mu-only mu-desk-notes" data-mu-desk="notes" aria-label="Notebook">
    <div class="mn" data-mn data-view="{{ $mnActive === 'new' && $mnNotes->isEmpty() ? 'page' : 'index' }}" data-first="{{ $mnNotes->isEmpty() ? '' : $mnNotes->first()->id }}">
        <div class="mn-book">
            <div class="mn-leaves">
                <span class="mn-gutter" aria-hidden="true"></span>

                {{-- LEFT PAGE: title, search, the contents --}}
                <div class="mn-page mn-page--left" data-mn-index>
                    <div class="mn-head">
                        <div class="mn-head__title">
                            <h2>Admin Notes</h2>
                            <p>Operational notes and handovers</p>
                        </div>
                        <aside class="mn-sticky" aria-hidden="false">
                            <strong translate="no">{{ $notesTotal ?? $notes->total() }}</strong>
                            <span>Notes in this book</span>
                            <em><b translate="no">{{ $mnPinned->count() }}</b> <span>Pinned</span></em>
                        </aside>
                        <form class="mn-search" method="GET" action="{{ route('admin.notes') }}" role="search">
                            <input type="text" name="q" value="{{ $searchQuery ?? '' }}" placeholder="Search title or note content..." aria-label="Search notes" autocomplete="off" />
                            <button type="submit" class="mn-icon-btn" title="{{ \App\Support\Admin\UiText::t('Search') }}"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="M16 16l4.5 4.5"/></svg><span class="sr-only">Search</span></button>
                            @if (!empty($searchQuery))
                                <a class="mn-clear" href="{{ route('admin.notes') }}">Clear</a>
                            @endif
                        </form>
                        <div class="mn-contents-bar">
                            <h3>Contents</h3>
                            <button type="button" class="mn-new" data-mn-open="new"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg> <span>New page</span></button>
                        </div>
                    </div>

                    <div class="mn-ruled mn-index" role="list">
                        @forelse ($mnNotes as $mnNote)
                            <button type="button" role="listitem" class="mn-entry" data-mn-open="{{ $mnNote->id }}" aria-pressed="{{ $mnActive === (string) $mnNote->id ? 'true' : 'false' }}" style="--i: {{ $loop->index }}">
                                <span class="mn-entry__title" translate="no">{{ $mnNote->title }}</span>
                                <span class="mn-entry__date" translate="no">{{ $mnNote->updated_at?->locale($mnLocale)->isoFormat('D MMM YYYY') }}@if ($mnNote->author?->name) · {{ $mnNote->author->name }}@endif</span>
                                @if ($mnNote->is_pinned)
                                    <svg class="mn-entry__mark" viewBox="0 0 16 22" width="12" height="17" aria-hidden="true"><path d="M1 1h14v20l-7-5-7 5z" fill="currentColor"/></svg>
                                @endif
                            </button>
                        @empty
                            <div class="mn-index__none">
                                @if (!empty($searchQuery))
                                    <span>No notes match your search</span>
                                    <span class="mn-index__hint">Try other words, or clear the search to see every note.</span>
                                @else
                                    <span>No notes yet</span>
                                    <span class="mn-index__hint">The first page is waiting for you.</span>
                                @endif
                            </div>
                        @endforelse
                    </div>

                    <div class="mn-foot mn-foot--left">
                        @if ($notes->hasPages())
                            @if ($notes->onFirstPage())
                                <span class="mn-turn is-off" aria-hidden="true">&larr;</span>
                            @else
                                <a class="mn-turn" href="{{ $notes->previousPageUrl() }}" rel="prev" title="{{ \App\Support\Admin\UiText::t('Previous pages') }}"><span aria-hidden="true">&larr;</span><span class="sr-only">Previous pages</span></a>
                            @endif
                            <span class="mn-folio"><span>Page</span> <strong translate="no">{{ $notes->currentPage() }} / {{ $notes->lastPage() }}</strong></span>
                            @if ($notes->hasMorePages())
                                <a class="mn-turn" href="{{ $notes->nextPageUrl() }}" rel="next" title="{{ \App\Support\Admin\UiText::t('Next pages') }}"><span aria-hidden="true">&rarr;</span><span class="sr-only">Next pages</span></a>
                            @else
                                <span class="mn-turn is-off" aria-hidden="true">&rarr;</span>
                            @endif
                        @else
                            <span class="mn-folio"><span>Page</span> <strong translate="no">1 / 1</strong></span>
                        @endif
                    </div>
                </div>

                {{-- RIGHT PAGE: the open note, written in place --}}
                <div class="mn-page mn-page--right" data-mn-pages>
                    <svg class="mn-clip" viewBox="0 0 40 110" width="34" height="94" aria-hidden="true"><path d="M26 14v62a10 10 0 0 1-20 0V22a15 15 0 0 1 30 0v56a20 20 0 0 1-40 0V30" transform="translate(2 4) scale(.92)" fill="none" stroke="#8d9099" stroke-width="3.2" stroke-linecap="round"/></svg>
                    <span class="mn-corner" aria-hidden="true"></span>
                    <span class="mn-flip" data-mn-flip aria-hidden="true"></span>

                    @foreach ($mnNotes as $mnNote)
                        @php
                            $mnId = (string) $mnNote->id;
                            $mnMine = $mnFrom === $mnId;
                            $mnPinChecked = $mnMine ? (bool) old('is_pinned') : (bool) $mnNote->is_pinned;
                        @endphp
                        <article class="mn-sheet" data-mn-sheet="{{ $mnId }}" @if ($mnActive !== $mnId) hidden @endif>
                            <span class="mn-ribbon" aria-hidden="true"></span>
                            <form id="mn-edit-{{ $mnId }}" class="mn-form" method="POST" action="{{ route('admin.notes.update', $mnNote->id) }}" data-mn-form>
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="nb_from" value="{{ $mnId }}">
                                <div class="mn-sheet__head">
                                    <p class="mn-by"><span>By</span> @if ($mnNote->author?->name)<span translate="no">{{ $mnNote->author->name }}</span>@else<span>Unknown</span>@endif</p>
                                    <p class="mn-stamp" translate="no" title="{{ \App\Support\Admin\UiText::t('Last edited') }}">{{ $mnNote->updated_at?->locale($mnLocale)->isoFormat('D MMM YYYY') }} · {{ $mnNote->updated_at?->format('H:i') }}</p>
                                    <input class="mn-title" name="title" value="{{ $mnMine ? old('title', $mnNote->title) : $mnNote->title }}" maxlength="180" required aria-label="Title" translate="no" autocomplete="off" />
                                    @if ($mnMine) @error('title')<p class="mn-err">{{ $message }}</p>@enderror @endif
                                </div>
                                <div class="mn-ruled mn-scroll">
                                    <textarea class="mn-body" name="body" maxlength="20000" required aria-label="Note Body" translate="no" data-mn-grow>{{ $mnMine ? old('body', $mnNote->body) : $mnNote->body }}</textarea>
                                    @if ($mnMine) @error('body')<p class="mn-err">{{ $message }}</p>@enderror @endif
                                </div>
                                <div class="mn-foot mn-foot--right">
                                    <button type="button" class="mn-back" data-mn-back><span aria-hidden="true">&larr;</span> <span>Back to contents</span></button>
                                    <label class="mn-pin"><input type="checkbox" name="is_pinned" value="1" @checked($mnPinChecked)> <span class="mn-pin__box" aria-hidden="true"></span> <span>Pin this note</span></label>
                                    <button type="submit" class="mn-save"><span>Save changes</span></button>
                                    <button type="submit" form="mn-del-{{ $mnId }}" class="mn-tear" data-mn-tear><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12l3-3 3 3 3-3 3 3 3-3 3 3"/><path d="M5 17h14"/></svg> <span>Tear out this page</span></button>
                                </div>
                            </form>
                            <form id="mn-del-{{ $mnId }}" method="POST" action="{{ route('admin.notes.delete', $mnNote->id) }}" data-confirm-message="{{ $mnDeleteText }}">
                                @csrf
                                @method('DELETE')
                            </form>
                        </article>
                    @endforeach

                    {{-- The fresh page --}}
                    <article class="mn-sheet mn-sheet--new" data-mn-sheet="new" @if ($mnActive !== 'new') hidden @endif>
                        <span class="mn-ribbon" aria-hidden="true"></span>
                        <form id="mn-create" class="mn-form" method="POST" action="{{ route('admin.notes.create') }}" data-mn-form>
                            @csrf
                            <input type="hidden" name="nb_from" value="new">
                            <div class="mn-sheet__head">
                                <p class="mn-by"><span>A fresh page</span></p>
                                <p class="mn-stamp" translate="no" title="{{ \App\Support\Admin\UiText::t('Today') }}">{{ now()->locale($mnLocale)->isoFormat('D MMM YYYY') }}</p>
                                <input class="mn-title" id="note-title" name="title" value="{{ $mnFrom === 'new' ? old('title') : '' }}" maxlength="180" required placeholder="Write the title here" aria-label="Title" translate="no" autocomplete="off" />
                                @if ($mnFrom === 'new') @error('title')<p class="mn-err">{{ $message }}</p>@enderror @endif
                            </div>
                            <div class="mn-ruled mn-scroll">
                                <textarea class="mn-body" id="note-body" name="body" maxlength="20000" required placeholder="Start writing here..." aria-label="Note Body" translate="no" data-mn-grow>{{ $mnFrom === 'new' ? old('body') : '' }}</textarea>
                                @if ($mnFrom === 'new') @error('body')<p class="mn-err">{{ $message }}</p>@enderror @endif
                            </div>
                            <div class="mn-foot mn-foot--right">
                                <button type="button" class="mn-back" data-mn-back><span aria-hidden="true">&larr;</span> <span>Back to contents</span></button>
                                <label class="mn-pin"><input type="checkbox" name="is_pinned" value="1" @checked($mnFrom === 'new' && old('is_pinned'))> <span class="mn-pin__box" aria-hidden="true"></span> <span>Pin this note</span></label>
                                <button type="submit" class="mn-save"><span>Save Note</span></button>
                            </div>
                        </form>
                    </article>
                </div>
            </div>
        </div>

        @if ($mnPinned->isNotEmpty())
            <nav class="mn-tabs" aria-label="Pinned">
                @foreach ($mnPinned->take(5) as $mnTab)
                    <button type="button" class="mn-tab" data-mn-open="{{ $mnTab->id }}" style="--c: {{ $mnTabColors[$loop->index % count($mnTabColors)] }}; --i: {{ $loop->index }}"><span translate="no">{{ $mnTab->title }}</span></button>
                @endforeach
            </nav>
        @endif
    </div>
</section>

<style>
    {{-- The notebook replaces the classic header, number cards, create card and board. --}}
    html[data-ui="modern"] [data-notes-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-notes {
        display: block !important; margin-bottom: 18px; color: rgba(255, 255, 255, .94);
        --mn-ink: rgba(255, 255, 255, .95); --mn-ink-soft: rgba(255, 255, 255, .66); --mn-rule: rgba(255, 255, 255, .075); --mn-margin: rgba(255, 255, 255, .16);
        --mn-edge: rgba(255, 255, 255, .16); --mn-edge-top: rgba(255, 255, 255, .38); --mn-hi: inset 0 1px 0 rgba(255, 255, 255, .18);
        --mn-page-fill: linear-gradient(180deg, rgba(255, 255, 255, calc(.07 + var(--mu-frost, 0) * .05)), rgba(255, 255, 255, calc(.03 + var(--mu-frost, 0) * .04)));
        --mn-blur: blur(calc(10px + var(--mu-frost, 0) * 22px)) saturate(150%);
        --mn-accent: rgba(255, 255, 255, .22);
        --mn-hand: inherit;
        --mn-script: "Segoe Script", "Snell Roundhand", "Brush Script MT", "Lucida Handwriting", cursive;
    }
    html[data-ui="modern"] .mu-desk-notes [hidden] { display: none !important; }
    html[data-ui="modern"] .mu-desk-notes :is(h2, h3, p) { margin: 0; }
    html[data-ui="modern"] .mu-desk-notes a:is(:link, :visited) { text-decoration: none; }
    html[data-ui="modern"] .mu-desk-notes button { font-family: inherit; }

    {{-- The frosted glass cover with a bright rim --}}
    html[data-ui="modern"] .mn { position: relative; max-width: 1280px; margin: 6px auto 0; padding: 0 34px 0 0; perspective: 2400px; animation: mn-land .8s cubic-bezier(.2, .8, .2, 1) backwards; }
    @keyframes mn-land { from { opacity: 0; transform: translateY(26px) rotateX(8deg); } }
    html[data-ui="modern"] .mn-book {
        position: relative; padding: 18px 20px 22px; border-radius: 16px 22px 22px 16px;
        background: linear-gradient(150deg, rgba(255, 255, 255, calc(.16 + var(--mu-frost, 0) * .08)), rgba(255, 255, 255, .05) 45%, rgba(10, 12, 20, .28));
        -webkit-backdrop-filter: blur(calc(14px + var(--mu-frost, 0) * 30px)) saturate(150%); backdrop-filter: blur(calc(14px + var(--mu-frost, 0) * 30px)) saturate(150%);
        border: 1px solid rgba(255, 255, 255, .22); border-top-color: rgba(255, 255, 255, .5);
        box-shadow: 0 34px 70px rgba(0, 0, 0, .45), 0 10px 18px rgba(0, 0, 0, .28), inset 0 1px 0 rgba(255, 255, 255, .35), inset 0 0 0 1px rgba(255, 255, 255, .05), inset 0 -2px 8px rgba(0, 0, 0, .2);
    }
    html[data-ui="modern"] .mn-book::before { content: ""; position: absolute; inset: 6px; border-radius: 11px 17px 17px 11px; border: 1px solid rgba(255, 255, 255, .14); pointer-events: none; }
    html[data-ui="modern"] .mn-book::after { content: ""; position: absolute; top: 18%; bottom: 18%; right: -6px; width: 8px; border-radius: 0 6px 6px 0; background: linear-gradient(90deg, rgba(255, 255, 255, .22), rgba(255, 255, 255, .08)); border: 1px solid rgba(255, 255, 255, .2); border-left: 0; box-shadow: 2px 0 6px rgba(0, 0, 0, .25); }

    {{-- Two clear glass leaves with a stack of glass page edges below --}}
    html[data-ui="modern"] .mn-leaves {
        position: relative; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); border-radius: 8px;
        height: clamp(600px, calc(100vh - 250px), 780px);
        box-shadow: 0 1px 0 rgba(255, 255, 255, .26), 0 2px 0 rgba(10, 12, 20, .35), 0 3px 0 rgba(255, 255, 255, .2), 0 4px 0 rgba(10, 12, 20, .3), 0 5px 0 rgba(255, 255, 255, .14), 0 6px 0 rgba(10, 12, 20, .26), 0 14px 22px rgba(0, 0, 0, .3);
    }
    html[data-ui="modern"] .mn-gutter { position: absolute; z-index: 6; top: 0; bottom: 0; left: 50%; width: 46px; margin-left: -23px; pointer-events: none;
        background: linear-gradient(90deg, transparent, rgba(0, 0, 0, .1) 32%, rgba(255, 255, 255, .2) 49.5%, rgba(255, 255, 255, .2) 50.5%, rgba(0, 0, 0, .1) 68%, transparent); }
    html[data-ui="modern"] .mn-gutter::after { content: ""; position: absolute; top: 14px; bottom: 14px; left: 50%; width: 2px; margin-left: -1px; border-radius: 2px; background: linear-gradient(180deg, transparent, rgba(255, 255, 255, .7) 15%, rgba(255, 255, 255, .7) 85%, transparent); box-shadow: 0 0 12px rgba(255, 255, 255, .45); }

    {{-- Glass pages --}}
    html[data-ui="modern"] .mn-page {
        position: relative; display: flex; flex-direction: column; min-width: 0; min-height: 0; overflow: hidden; color: var(--mn-ink);
        background: var(--mn-page-fill), rgba(10, 12, 20, .22);
        -webkit-backdrop-filter: var(--mn-blur); backdrop-filter: var(--mn-blur);
        border: 1px solid var(--mn-edge); border-top-color: var(--mn-edge-top);
    }
    html[data-ui="modern"] .mn-page--left { border-radius: 8px 0 0 8px; border-right-color: transparent; box-shadow: var(--mn-hi), inset -30px 0 34px -26px rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mn-page--right { border-radius: 0 8px 8px 0; border-left-color: transparent; box-shadow: var(--mn-hi), inset 30px 0 34px -26px rgba(255, 255, 255, .16); perspective: 1800px; }
    html[data-ui="modern"] .mn-page::before { content: ""; position: absolute; z-index: 1; top: 0; bottom: 0; left: 60px; width: 0; border-left: 1px solid var(--mn-margin); pointer-events: none; }
    html[data-ui="modern"] .mn-page--right::before { left: 62px; }
    html[data-ui="modern"] .mn-page > :not(.mn-flip, .mn-corner, .mn-clip) { position: relative; z-index: 2; }

    {{-- Faint ruled lines (they scroll with the writing) --}}
    html[data-ui="modern"] .mn-ruled { background: repeating-linear-gradient(180deg, transparent 0 27px, var(--mn-rule) 27px 28px) 0 0 / 100% 28px local; }

    {{-- Left page --}}
    html[data-ui="modern"] .mn-head { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 8px 14px; padding: 26px 30px 6px 84px; flex: none; }
    html[data-ui="modern"] .mn-head__title h2 { font-family: var(--mn-script); font-weight: 700; font-size: clamp(1.8rem, 2.6vw, 2.5rem); line-height: 1.15; color: var(--mn-ink); text-shadow: 0 2px 12px rgba(0, 0, 0, .35); }
    html[data-ui="modern"] .mn-head__title p { margin-top: 4px; font-size: 13.5px; color: var(--mn-ink-soft); }
    html[data-ui="modern"] .mn-sticky { grid-row: 1; grid-column: 2; align-self: start; display: grid; gap: 1px; width: 128px; padding: 11px 12px 9px; text-align: center; color: var(--mn-ink);
        background: linear-gradient(180deg, rgba(255, 255, 255, .2), rgba(255, 255, 255, .08)); border: 1px solid rgba(255, 255, 255, .22); border-top-color: rgba(255, 255, 255, .45); border-radius: 12px;
        -webkit-backdrop-filter: blur(12px); backdrop-filter: blur(12px); box-shadow: 0 8px 18px rgba(0, 0, 0, .28), var(--mn-hi); }
    html[data-ui="modern"] .mn-sticky strong { font-size: 2rem; line-height: 1; font-family: var(--mn-script); color: #fff; }
    html[data-ui="modern"] .mn-sticky span { font-size: 11.5px; line-height: 1.25; color: var(--mn-ink-soft); }
    html[data-ui="modern"] .mn-sticky em { margin-top: 4px; font-style: normal; font-size: 12px; padding-top: 4px; border-top: 1px solid rgba(255, 255, 255, .2); color: var(--mn-ink); }
    html[data-ui="modern"] .mn-sticky em span { font-size: 12px; color: var(--mn-ink-soft); }
    html[data-ui="modern"] .mn-search { grid-column: 1 / -1; position: relative; display: flex; align-items: center; gap: 8px; }
    html[data-ui="modern"] .mn-search input { flex: 1 1 auto; min-width: 0; height: 38px; padding: 0 14px; font-size: 14px; color: var(--mn-ink); background: rgba(255, 255, 255, .07); border: 1px solid rgba(255, 255, 255, .2); border-top-color: rgba(255, 255, 255, .3); border-radius: 12px; outline: none; transition: background .2s, border-color .2s; }
    html[data-ui="modern"] .mn-search input:focus { background: rgba(255, 255, 255, .14); border-color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mn-icon-btn { display: grid; place-items: center; width: 38px; height: 38px; border-radius: 50%; cursor: pointer; color: var(--mn-ink); background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .28); box-shadow: var(--mn-hi); transition: background .2s, transform .2s; }
    html[data-ui="modern"] .mn-icon-btn:hover { background: rgba(255, 255, 255, .18); transform: rotate(-8deg); }
    html[data-ui="modern"] .mn-clear { font-size: 13px; color: rgba(255, 255, 255, .8) !important; text-decoration: underline !important; text-underline-offset: 3px; }
    html[data-ui="modern"] .mn-contents-bar { grid-column: 1 / -1; display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 4px; padding-bottom: 6px; border-bottom: 1px solid rgba(255, 255, 255, .22); box-shadow: 0 1px 0 rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mn-contents-bar h3 { font-family: var(--mn-script); font-size: 1.15rem; color: var(--mn-ink); }
    html[data-ui="modern"] .mn-new { display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px; cursor: pointer; font-size: 13px; font-weight: 700; color: #fff; background: linear-gradient(180deg, rgba(255, 255, 255, .26), rgba(255, 255, 255, .1)); border: 1px solid rgba(255, 255, 255, .35); border-top-color: rgba(255, 255, 255, .55); border-radius: 999px; box-shadow: 0 6px 14px rgba(0, 0, 0, .25), var(--mn-hi); transition: transform .15s, background .2s; }
    html[data-ui="modern"] .mn-new:hover { transform: translateY(-2px); background: linear-gradient(180deg, rgba(255, 255, 255, .34), rgba(255, 255, 255, .16)); }
    html[data-ui="modern"] .mn-new:active { transform: translateY(1px); }

    html[data-ui="modern"] .mn-index { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 0 22px 0 84px; scrollbar-width: thin; scrollbar-color: rgba(255, 255, 255, .3) transparent; }
    html[data-ui="modern"] .mn-entry { position: relative; display: grid; grid-template-rows: 28px 28px; width: 100%; padding: 0 22px 0 8px; text-align: left; cursor: pointer; color: var(--mn-ink); background: transparent; border: 0; border-radius: 6px; animation: mn-ink-in .5s ease backwards; animation-delay: calc(.25s + var(--i, 0) * 40ms); transition: background .2s, transform .2s; }
    @keyframes mn-ink-in { from { opacity: 0; transform: translateX(-10px); } }
    html[data-ui="modern"] .mn-entry:hover { background: rgba(255, 255, 255, .1); transform: translateX(3px); }
    html[data-ui="modern"] .mn-entry:focus-visible { outline: 2px solid rgba(255, 255, 255, .8); outline-offset: 1px; }
    html[data-ui="modern"] .mn-entry[aria-pressed="true"] { background: linear-gradient(180deg, transparent 10%, rgba(255, 255, 255, .16) 10% 94%, transparent 94%); box-shadow: inset 2px 0 0 rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .mn-entry__title { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 15.5px; line-height: 28px; font-weight: 700; }
    html[data-ui="modern"] .mn-entry__date { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 12px; line-height: 28px; color: var(--mn-ink-soft); }
    html[data-ui="modern"] .mn-entry__mark { position: absolute; right: 6px; top: 0; color: rgba(255, 255, 255, .85); filter: drop-shadow(0 0 6px rgba(255, 255, 255, .4)); }
    html[data-ui="modern"] .mn-index__none { display: grid; grid-template-rows: 56px auto; padding: 0 8px; font-family: var(--mn-script); font-size: 1.15rem; line-height: 56px; color: var(--mn-ink-soft); }
    html[data-ui="modern"] .mn-index__hint { font-family: inherit; font-size: 13.5px; line-height: 28px; }

    html[data-ui="modern"] .mn-foot { flex: none; display: flex; align-items: center; gap: 10px; padding: 12px 30px 18px 84px; border-top: 1px solid rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mn-foot--left { justify-content: space-between; }
    html[data-ui="modern"] .mn-folio { font-size: 13px; color: var(--mn-ink-soft); }
    html[data-ui="modern"] .mn-folio strong { color: var(--mn-ink); }
    html[data-ui="modern"] .mn-turn { display: grid; place-items: center; width: 34px; height: 30px; font-size: 18px; color: var(--mn-ink) !important; background: rgba(255, 255, 255, .07); border: 1px solid rgba(255, 255, 255, .28); border-radius: 999px; transition: background .2s, transform .2s; }
    html[data-ui="modern"] a.mn-turn:hover { background: rgba(255, 255, 255, .2); transform: translateY(-2px); }
    html[data-ui="modern"] .mn-turn.is-off { opacity: .28; }

    {{-- Right page: the sheet --}}
    html[data-ui="modern"] .mn-sheet { position: relative; flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; transform-origin: left center; }
    html[data-ui="modern"] .mn-form { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; }
    html[data-ui="modern"] .mn-sheet__head { position: relative; flex: none; display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 2px 12px; padding: 26px 74px 4px 84px; border-bottom: 1px solid rgba(255, 255, 255, .22); margin-bottom: 0; }
    html[data-ui="modern"] .mn-by { font-size: 13px; color: var(--mn-ink-soft); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mn-stamp { justify-self: end; padding: 3px 11px; font-family: ui-monospace, "Cascadia Mono", Consolas, monospace; font-size: 11.5px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: rgba(255, 255, 255, .9); background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .45); border-radius: 999px; white-space: nowrap; }
    html[data-ui="modern"] .mn-title { grid-column: 1 / -1; width: 100%; min-width: 0; height: 56px; padding: 0 4px; font-family: var(--mn-script); font-weight: 700; font-size: 1.7rem; color: var(--mn-ink); background: transparent; border: 0; outline: none; border-radius: 8px; transition: background .2s; }
    html[data-ui="modern"] .mn-scroll { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 0 30px 0 84px; scrollbar-width: thin; scrollbar-color: rgba(255, 255, 255, .3) transparent; }
    html[data-ui="modern"] .mn-body { display: block; width: 100%; min-height: 100%; padding: 0 4px; resize: none; overflow: hidden; font-family: inherit; font-size: 15.5px; line-height: 28px; color: var(--mn-ink); background: transparent; border: 0; outline: none; }
    html[data-ui="modern"] .mn-err { margin: 2px 0 0; padding: 2px 4px; font-size: 13px; color: #fb7185; grid-column: 1 / -1; }
    html[data-ui="modern"] .mn-foot--right { flex-wrap: wrap; row-gap: 8px; padding-right: 64px; }
    html[data-ui="modern"] .mn-pin { display: inline-flex; align-items: center; gap: 8px; cursor: pointer; font-size: 13px; color: var(--mn-ink); }
    html[data-ui="modern"] .mn-pin input { position: absolute; opacity: 0; pointer-events: none; }
    html[data-ui="modern"] .mn-pin__box { width: 18px; height: 18px; border: 1px solid rgba(255, 255, 255, .6); border-radius: 6px; background: rgba(255, 255, 255, .08); position: relative; transition: background .2s; }
    html[data-ui="modern"] .mn-pin input:checked + .mn-pin__box { background: rgba(255, 255, 255, .85); border-color: #fff; box-shadow: 0 0 10px rgba(255, 255, 255, .45); }
    html[data-ui="modern"] .mn-pin input:checked + .mn-pin__box::after { content: ""; position: absolute; left: 5px; top: 1px; width: 5px; height: 10px; border: solid #23283a; border-width: 0 2.5px 2.5px 0; transform: rotate(40deg); }
    html[data-ui="modern"] .mn-pin input:focus-visible + .mn-pin__box { outline: 2px solid rgba(255, 255, 255, .9); outline-offset: 2px; }
    html[data-ui="modern"] .mn-save { margin-left: auto; padding: 7px 18px; cursor: pointer; font-size: 13.5px; font-weight: 700; color: #fff; background: linear-gradient(180deg, rgba(255, 255, 255, .26), rgba(255, 255, 255, .1)); border: 1px solid rgba(255, 255, 255, .35); border-top-color: rgba(255, 255, 255, .55); border-radius: 999px; box-shadow: 0 6px 14px rgba(0, 0, 0, .25), var(--mn-hi); transition: transform .15s, box-shadow .15s, background .2s; }
    html[data-ui="modern"] .mn-save:hover { transform: translateY(-2px); background: linear-gradient(180deg, rgba(255, 255, 255, .34), rgba(255, 255, 255, .16)); }
    html[data-ui="modern"] .mn-form[data-dirty] .mn-save { background: linear-gradient(180deg, rgba(255, 255, 255, .42), rgba(255, 255, 255, .2)); animation: mn-glow 1.8s ease-in-out infinite; }
    @keyframes mn-glow { 50% { box-shadow: 0 6px 14px rgba(0, 0, 0, .25), 0 0 0 4px rgba(255, 255, 255, .2), var(--mn-hi); } }
    html[data-ui="modern"] .mn-tear { display: inline-flex; align-items: center; gap: 6px; padding: 6px 13px; cursor: pointer; font-size: 12.5px; color: #e4e4e7; background: rgba(255, 255, 255, .06); border: 1px dashed rgba(255, 255, 255, .4); border-radius: 999px; transition: background .2s, color .2s; }
    html[data-ui="modern"] .mn-tear:hover, html[data-ui="modern"] .mn-tear:focus-visible { background: rgba(255, 255, 255, .22); color: #fff; }
    html[data-ui="modern"] .mn-sheet:has(.mn-tear:hover) .mn-title, html[data-ui="modern"] .mn-sheet:has(.mn-tear:focus-visible) .mn-title { text-decoration: line-through wavy rgba(255, 255, 255, .7) 2px; }
    html[data-ui="modern"] .mn-sheet:has(.mn-tear:hover) .mn-body, html[data-ui="modern"] .mn-sheet:has(.mn-tear:focus-visible) .mn-body { opacity: .55; }
    html[data-ui="modern"] .mn-sheet.is-tearing { animation: mn-rip .6s ease; }
    @keyframes mn-rip { 15% { transform: translateX(-6px) rotate(-1deg); } 35% { transform: translateX(7px) rotate(1.2deg); } 55% { transform: translateX(-5px) rotate(-.8deg); } 75% { transform: translateX(4px) rotate(.5deg); } }
    html[data-ui="modern"] .mn-back { display: none; }

    {{-- Ribbon bookmark: a slim translucent ribbon drops down for a pinned note --}}
    html[data-ui="modern"] .mn-ribbon { position: absolute; z-index: 3; top: 0; right: 30px; width: 18px; height: 0; overflow: hidden; background: linear-gradient(90deg, rgba(255, 255, 255, .3), rgba(255, 255, 255, .55) 50%, rgba(255, 255, 255, .3)); clip-path: polygon(0 0, 100% 0, 100% 100%, 50% 84%, 0 100%); filter: drop-shadow(0 4px 6px rgba(0, 0, 0, .3)); transition: height .55s cubic-bezier(.3, 1.4, .5, 1); pointer-events: none; }
    html[data-ui="modern"] .mn-sheet:has(.mn-pin input:checked) .mn-ribbon { height: 92px; }

    {{-- Clip, page corner, page turn --}}
    html[data-ui="modern"] .mn-clip { position: absolute; z-index: 4; top: -14px; left: 22px; opacity: .55; filter: drop-shadow(0 2px 3px rgba(0, 0, 0, .3)); pointer-events: none; transform: rotate(-4deg); }
    html[data-ui="modern"] .mn-corner { position: absolute; z-index: 5; right: 0; bottom: 0; width: 38px; height: 38px; pointer-events: none; background: linear-gradient(315deg, rgba(255, 255, 255, .06) 0, rgba(255, 255, 255, .06) 49%, rgba(255, 255, 255, .4) 50%, rgba(255, 255, 255, .2) 100%); border-radius: 20px 0 0 0; box-shadow: -3px -3px 8px rgba(0, 0, 0, .2); }
    html[data-ui="modern"] .mn-flip { position: absolute; z-index: 7; inset: 0; pointer-events: none; opacity: 0; transform-origin: left center; border-radius: 0 8px 8px 0;
        background: repeating-linear-gradient(180deg, transparent 0 27px, rgba(255, 255, 255, .08) 27px 28px), linear-gradient(90deg, rgba(255, 255, 255, .28), rgba(255, 255, 255, .14) 30%, rgba(255, 255, 255, .2));
        border: 1px solid rgba(255, 255, 255, .4); -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); box-shadow: 0 0 30px rgba(0, 0, 0, .35); }
    html[data-ui="modern"] .mn-flip.is-turning { animation: mn-turn .75s cubic-bezier(.5, .1, .3, 1) forwards; }
    @keyframes mn-turn { 0% { opacity: 1; transform: rotateY(0deg); } 72% { opacity: 1; transform: rotateY(-150deg); } 100% { opacity: 0; transform: rotateY(-178deg); } }

    {{-- Tinted glass tabs along the edge for pinned notes --}}
    html[data-ui="modern"] .mn-tabs { position: absolute; z-index: 1; top: 96px; right: 0; display: grid; gap: 7px; justify-items: start; }
    html[data-ui="modern"] .mn-tab { display: block; width: 34px; max-height: 128px; min-height: 70px; padding: 10px 0 10px 4px; cursor: pointer; writing-mode: vertical-rl; text-align: left; overflow: hidden; color: #fff; background: linear-gradient(90deg, rgba(255, 255, 255, .22), rgba(255, 255, 255, .06)), color-mix(in srgb, var(--c) 55%, transparent); border: 1px solid rgba(255, 255, 255, .3); border-left: 0; border-radius: 0 10px 10px 0; -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); box-shadow: 3px 3px 10px rgba(0, 0, 0, .3), var(--mn-hi); font-size: 12.5px; font-weight: 700; text-shadow: 0 1px 3px rgba(0, 0, 0, .5); transform: translateX(-6px); transition: transform .25s cubic-bezier(.3, 1.4, .5, 1); animation: mn-tab-in .6s cubic-bezier(.3, 1.4, .5, 1) backwards; animation-delay: calc(.5s + var(--i, 0) * 90ms); }
    html[data-ui="modern"] .mn-tab span { display: block; max-height: 108px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    @keyframes mn-tab-in { from { transform: translateX(-34px); opacity: 0; } }
    html[data-ui="modern"] .mn-tab:hover, html[data-ui="modern"] .mn-tab:focus-visible { transform: translateX(2px); outline: none; }

    {{-- The dashboard paints every field dark with !important; the glass fields are white writing on clear glass, so they answer with more weight. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page .mu-desk-notes :is(input.mn-title, textarea.mn-body, .mn-search input):not(#mn-ink) { color: rgba(255, 255, 255, .96) !important; background-color: transparent !important; border-color: transparent !important; box-shadow: none !important; border-radius: 8px !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .mu-desk-notes .mn-search input:not(#mn-ink) { background-color: rgba(255, 255, 255, .07) !important; border-color: rgba(255, 255, 255, .2) !important; border-top-color: rgba(255, 255, 255, .3) !important; border-radius: 12px !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .mu-desk-notes :is(input.mn-title, textarea.mn-body, .mn-search input):not(#mn-ink)::placeholder { color: rgba(255, 255, 255, .55) !important; opacity: 1 !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .mu-desk-notes :is(input.mn-title, textarea.mn-body):not(#mn-ink):focus { background-color: rgba(255, 255, 255, .07) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .mu-desk-notes .mn-search input:not(#mn-ink):focus { background-color: rgba(255, 255, 255, .14) !important; border-color: rgba(255, 255, 255, .5) !important; }

    {{-- Phone and small tablets: one page at a time --}}
    @media (max-width: 860px) {
        html[data-ui="modern"] .mn { padding: 0; }
        html[data-ui="modern"] .mn-book { padding: 12px 10px 14px; }
        html[data-ui="modern"] .mn-book::before { inset: 4px; }
        html[data-ui="modern"] .mn-leaves { grid-template-columns: minmax(0, 1fr); height: clamp(560px, calc(100vh - 190px), 820px); }
        html[data-ui="modern"] .mn-gutter, html[data-ui="modern"] .mn-tabs { display: none; }
        html[data-ui="modern"] .mn-page { border-radius: 8px; box-shadow: var(--mn-hi); border-color: var(--mn-edge); border-top-color: var(--mn-edge-top); }
        html[data-ui="modern"] .mn[data-view="index"] .mn-page--right { display: none; }
        html[data-ui="modern"] .mn[data-view="page"] .mn-page--left { display: none; }
        html[data-ui="modern"] .mn-page::before, html[data-ui="modern"] .mn-page--right::before { left: 34px; }
        html[data-ui="modern"] .mn-head { padding: 20px 16px 6px 48px; }
        html[data-ui="modern"] .mn-sticky { width: 104px; }
        html[data-ui="modern"] .mn-index { padding: 0 12px 0 48px; }
        html[data-ui="modern"] .mn-sheet__head { padding: 22px 40px 4px 48px; }
        html[data-ui="modern"] .mn-scroll { padding: 0 14px 0 48px; }
        html[data-ui="modern"] .mn-foot { padding: 10px 14px 14px 48px; }
        html[data-ui="modern"] .mn-ribbon { right: 14px; }
        html[data-ui="modern"] .mn-clip { left: 6px; }
        html[data-ui="modern"] .mn-title { font-size: 1.2rem; }
        html[data-ui="modern"] .mn-back { display: inline-flex; align-items: center; gap: 6px; flex: 1 0 100%; padding: 0; cursor: pointer; font-size: 13px; color: var(--mn-ink-soft); background: transparent; border: 0; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-notes, html[data-ui="modern"] .mu-desk-notes * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mn-flip { display: none; }
    }
    @media (prefers-reduced-transparency: reduce) {
        html[data-ui="modern"] .mu-only.mu-desk-notes { --mn-page-fill: linear-gradient(180deg, rgba(58, 62, 76, .96), rgba(44, 48, 60, .96)); --mn-blur: none; }
        html[data-ui="modern"] .mn-book { background: rgba(70, 74, 90, .96); -webkit-backdrop-filter: none; backdrop-filter: none; }
        html[data-ui="modern"] .mn-sticky, html[data-ui="modern"] .mn-tab, html[data-ui="modern"] .mn-flip { -webkit-backdrop-filter: none; backdrop-filter: none; }
        html[data-ui="modern"] .mn-sticky, html[data-ui="modern"] .mn-tab { background-color: rgba(70, 74, 90, .96); }
    }
</style>

<script>
    (function () {
        if (document.documentElement.dataset.ui !== 'modern') { return; }
        var root = document.querySelector('[data-mn]');
        if (!root) { return; }
        var sheets = Array.prototype.slice.call(root.querySelectorAll('[data-mn-sheet]'));
        var entries = Array.prototype.slice.call(root.querySelectorAll('.mn-entry'));
        var flip = root.querySelector('[data-mn-flip]');
        var shown = sheets.filter(function (s) { return !s.hidden; })[0];
        var current = shown ? shown.dataset.mnSheet : '';

        function grow(t) {
            var scroller = t.closest('.mn-scroll');
            t.style.height = 'auto';
            var min = scroller ? scroller.clientHeight : 0;
            t.style.height = Math.max(t.scrollHeight, min) + 'px';
        }
        function growAll() { sheets.forEach(function (s) { if (!s.hidden) { s.querySelectorAll('[data-mn-grow]').forEach(grow); } }); }

        function open(id, animate) {
            var target = sheets.filter(function (s) { return s.dataset.mnSheet === id; })[0];
            if (!target) { return; }
            if (animate && flip && id !== current) {
                flip.classList.remove('is-turning');
                void flip.offsetWidth;
                flip.classList.add('is-turning');
            }
            sheets.forEach(function (s) { s.hidden = s !== target; });
            entries.forEach(function (e) { e.setAttribute('aria-pressed', e.dataset.mnOpen === id ? 'true' : 'false'); });
            current = id;
            root.dataset.view = 'page';
            growAll();
            var title = target.querySelector('.mn-title');
            if (id === 'new' && title && window.matchMedia('(min-width: 861px)').matches) { title.focus({ preventScroll: true }); }
        }
        if (flip) { flip.addEventListener('animationend', function () { flip.classList.remove('is-turning'); }); }

        root.addEventListener('click', function (e) {
            var opener = e.target.closest('[data-mn-open]');
            if (opener) { open(opener.dataset.mnOpen, true); return; }
            if (e.target.closest('[data-mn-back]')) { root.dataset.view = 'index'; return; }
            var tear = e.target.closest('[data-mn-tear]');
            if (tear) {
                var sheet = tear.closest('.mn-sheet');
                sheet.classList.add('is-tearing');
                setTimeout(function () { sheet.classList.remove('is-tearing'); }, 650);
            }
        });

        root.addEventListener('input', function (e) {
            var form = e.target.closest('[data-mn-form]');
            if (form) { form.setAttribute('data-dirty', ''); }
            if (e.target.matches('[data-mn-grow]')) { grow(e.target); }
        });

        // Remember which page was being written, so the notebook opens on it after saving.
        root.addEventListener('submit', function (e) {
            try {
                var form = e.target;
                if (!form.matches('[data-mn-form]')) { return; }
                var from = form.querySelector('[name="nb_from"]');
                if (from && from.value === 'new') {
                    sessionStorage.setItem('mn.created', form.querySelector('[name="title"]').value.trim());
                    sessionStorage.removeItem('mn.open');
                } else if (from) {
                    sessionStorage.setItem('mn.open', from.value);
                }
            } catch (err) {}
        });

        try {
            var created = sessionStorage.getItem('mn.created'), saved = sessionStorage.getItem('mn.open');
            sessionStorage.removeItem('mn.created'); sessionStorage.removeItem('mn.open');
            if (created) {
                var hit = sheets.filter(function (s) { var t = s.querySelector('.mn-title'); return s.dataset.mnSheet !== 'new' && t && t.value === created; })[0];
                if (hit) { open(hit.dataset.mnSheet, false); root.dataset.view = 'index'; }
            } else if (saved) {
                var back = sheets.filter(function (s) { return s.dataset.mnSheet === saved; })[0];
                if (back) { open(saved, false); root.dataset.view = 'index'; }
            }
        } catch (err) {}

        window.addEventListener('resize', growAll);
        if (document.fonts && document.fonts.ready) { document.fonts.ready.then(growAll); }
        growAll();
    })();
</script>
