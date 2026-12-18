<x-admin-layout title="Admin Notes" heading="Admin Notes">
    @php
        $pageNotes = $notes->getCollection();
        $pinnedOnPage = $pageNotes->where('is_pinned', true)->count();
        $updatedToday = $pageNotes->filter(fn ($n) => $n->updated_at && $n->updated_at->isToday())->count();
    @endphp

    {{-- Modern view only: the notebook (partials/modern-desk/notes); it hides the classic block below. --}}
    @include('partials.modern-desk.notes')

    <div class="space-y-5" data-notes-classic>
    <x-ui.page-header title="Admin Notes" description="Operational notes and handovers" help="Capture operational context, deployment reminders and incident handover details in one place." icon="notebook-pen" />

    <section class="ds-stats">
        <x-ui.stat label="Total" :value="$notes->total()" icon="notebook-pen" />
        <x-ui.stat label="Pinned" :value="$pinnedOnPage" hint="On this page." icon="tags" :tone="$pinnedOnPage > 0 ? 'warning' : null" />
        <x-ui.stat label="Updated Today" :value="$updatedToday" hint="On this page." icon="clock" />
    </section>

    <section class="grid gap-4 xl:grid-cols-[340px,1fr] xl:items-start">
        <x-ui.card title="Create Note" icon="notebook-pen" description="Use pinned notes for priority instructions.">
            <form method="POST" action="{{ route('admin.notes.create') }}" class="grid gap-3">
                @csrf
                <div>
                    <label class="ds-label" for="note-title">Title</label>
                    <input id="note-title" name="title" value="{{ old('title') }}" required maxlength="180" class="ds-input mt-1 w-full @error('title') is-invalid @enderror" />
                    <x-ui.field-error name="title" />
                </div>
                <div>
                    <label class="ds-label" for="note-body">Note Body</label>
                    <textarea id="note-body" name="body" rows="8" required maxlength="20000" class="ds-input mt-1 w-full @error('body') is-invalid @enderror">{{ old('body') }}</textarea>
                    <x-ui.field-error name="body" />
                </div>
                <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="is_pinned" value="1" @checked(old('is_pinned')) class="rounded border-slate-300">
                    Pin this note
                </label>
                <div><x-ui.button variant="primary" type="submit" icon="save">Save Note</x-ui.button></div>
            </form>
        </x-ui.card>

        <x-ui.card title="Notes Board" icon="clipboard-list">
            <x-slot:actions><span class="text-xs text-slate-500">Showing {{ $notes->count() }} / {{ $notes->total() }}</span></x-slot:actions>
            <form method="GET" action="{{ route('admin.notes') }}" class="mb-4 flex flex-wrap items-center gap-2">
                <input type="text" name="q" value="{{ $searchQuery ?? '' }}" placeholder="Search title or note content..." aria-label="Search notes" class="ds-input min-w-0 flex-1" />
                <x-ui.button variant="secondary" type="submit" icon="search">Search</x-ui.button>
                @if(!empty($searchQuery))
                    <x-ui.button variant="ghost" icon="x" :href="route('admin.notes')">Clear</x-ui.button>
                @endif
            </form>

            <div class="grid gap-3 md:grid-cols-2 2xl:grid-cols-3">
                @forelse($notes as $note)
                    <article class="rounded-xl border {{ $note->is_pinned ? 'border-amber-300 bg-amber-50/30' : 'border-slate-200 bg-slate-50/40' }} p-3">
                        <div class="flex items-start justify-between gap-2">
                            <h5 class="text-sm font-semibold text-slate-900 leading-tight" translate="no">{{ $note->title }}</h5>
                            @if($note->is_pinned)
                                <x-ui.badge tone="warning" icon="tags" label="Pinned" />
                            @endif
                        </div>
                        <p class="mt-2 line-clamp-6 whitespace-pre-wrap text-xs text-slate-700" translate="no">{{ $note->body }}</p>
                        <p class="mt-2 text-[11px] text-slate-500">
                            <span>By</span> @if($note->author?->name)<span translate="no">{{ $note->author->name }}</span>@else<span>Unknown</span>@endif | <span>{{ $note->updated_at?->format('Y-m-d H:i') }}</span>
                        </p>

                        <details class="mt-2 rounded-md border border-slate-200 bg-white">
                            <summary class="cursor-pointer px-2 py-1.5 text-xs font-medium text-slate-600">Edit</summary>
                            <form method="POST" action="{{ route('admin.notes.update', $note->id) }}" class="grid gap-2 border-t border-slate-200 px-2 py-2">
                                @csrf
                                @method('PATCH')
                                <input name="title" value="{{ $note->title }}" maxlength="180" required aria-label="Title" class="ds-input w-full" />
                                <textarea name="body" rows="5" maxlength="20000" required aria-label="Note Body" class="ds-input w-full">{{ $note->body }}</textarea>
                                <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                                    <input type="checkbox" name="is_pinned" value="1" @checked($note->is_pinned) class="rounded border-slate-300">
                                    Pin this note
                                </label>
                                <div><x-ui.button variant="secondary" size="sm" type="submit" icon="save">Update</x-ui.button></div>
                            </form>
                        </details>

                        <form method="POST" action="{{ route('admin.notes.delete', $note->id) }}" class="mt-2" onsubmit="return confirm('Delete this note?');">
                            @csrf
                            @method('DELETE')
                            <x-ui.button variant="danger" size="sm" type="submit" icon="trash-2">Delete</x-ui.button>
                        </form>
                    </article>
                @empty
                    <div class="col-span-full">
                        @if(!empty($searchQuery))
                            <x-ui.empty icon="search" title="No notes match your search" text="Try other words, or clear the search to see every note.">
                                <x-ui.button variant="secondary" icon="x" :href="route('admin.notes')">Clear</x-ui.button>
                            </x-ui.empty>
                        @else
                            <x-ui.empty icon="notebook-pen" title="No notes yet" text="Create your first admin note from the left panel." />
                        @endif
                    </div>
                @endforelse
            </div>

            <div class="mt-5">{{ $notes->links() }}</div>
        </x-ui.card>
    </section>
    </div>
</x-admin-layout>
