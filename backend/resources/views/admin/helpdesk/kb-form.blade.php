<x-helpdesk.page :title="$article ? 'Edit article' : 'New article'" description="Write in Markdown" help="Markdown. Raw HTML is removed and only safe links are kept when the article is shown.">
    <form method="post" action="{{ $article ? route('admin.helpdesk.kb.update', ['articleId' => $article->id]) : route('admin.helpdesk.kb.store') }}" class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-kb-form>
        @csrf
        <label class="text-xs text-slate-600">Title<input class="pr-field w-full" name="title" value="{{ old('title', $article?->title) }}" required maxlength="190"></label>
        <label class="text-xs text-slate-600">Category<input class="pr-field w-full" name="category" value="{{ old('category', $article?->category) }}" maxlength="120"></label>
        <label class="text-xs text-slate-600">Status<select name="status" class="pr-field w-full"><option value="draft" @selected(old('status', $article?->status) === 'draft')>Draft (only editors see it)</option><option value="published" @selected(old('status', $article?->status) === 'published')>Published</option></select></label>
        <label class="text-xs text-slate-600">Article (Markdown)<textarea class="pr-field w-full font-mono" name="body_markdown" rows="16" required maxlength="100000">{{ old('body_markdown', $article?->body_markdown) }}</textarea></label>
        <div><button class="pr-btn" type="submit">Save</button> <a class="pr-btn pr-btn-secondary" href="{{ route('admin.helpdesk.kb') }}">Cancel</a></div>
    </form>
</x-helpdesk.page>
