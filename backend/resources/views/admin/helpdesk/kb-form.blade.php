<x-helpdesk.page :title="$article ? 'Edit article' : 'New article'" description="Write in Markdown" help="Markdown. Raw HTML is removed and only safe links are kept when the article is shown.">
    {{-- Modern view only: the restyle of this sheet (partials/modern-desk/helpdesk-forms). --}}
    @include('partials.modern-desk.helpdesk-forms')
    <form method="post" action="{{ $article ? route('admin.helpdesk.kb.update', ['articleId' => $article->id]) : route('admin.helpdesk.kb.store') }}" class="space-y-5" data-kb-form>
        @csrf
        <x-ui.card title="Article" icon="file-text"><div class="grid gap-3">
        <label class="text-xs text-slate-600">Title<input class="pr-field w-full" name="title" value="{{ old('title', $article?->title) }}" required maxlength="190"></label>
        <label class="text-xs text-slate-600">Category<input class="pr-field w-full" name="category" value="{{ old('category', $article?->category) }}" maxlength="120"></label>
        <label class="text-xs text-slate-600">Status<select name="status" class="pr-field w-full"><option value="draft" @selected(old('status', $article?->status) === 'draft')>Draft (only editors see it)</option><option value="published" @selected(old('status', $article?->status) === 'published')>Published</option></select></label>
        <label class="text-xs text-slate-600">Article (Markdown)<textarea class="pr-field w-full font-mono" name="body_markdown" rows="16" required maxlength="100000">{{ old('body_markdown', $article?->body_markdown) }}</textarea></label>
        </div></x-ui.card>
        <div class="flex flex-wrap gap-2"><x-ui.button variant="primary" type="submit" icon="save">Save</x-ui.button> <x-ui.button :href="route('admin.helpdesk.kb')">Cancel</x-ui.button></div>
    </form>
</x-helpdesk.page>
