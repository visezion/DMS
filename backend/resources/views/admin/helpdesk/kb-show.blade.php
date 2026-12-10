<x-helpdesk.page :title="$article->title" :description="'Updated '.$article->updated_at->toDateString().($article->status !== 'published' ? ' · DRAFT' : '')" :help="($article->category ? 'Category: '.$article->category.'. ' : '').'Knowledge base article. A draft is only visible to technicians.'">
    <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="space-y-3 text-sm text-slate-800 [&_a]:text-skyline [&_a]:underline [&_h1]:text-xl [&_h1]:font-semibold [&_h2]:text-lg [&_h2]:font-semibold [&_h3]:font-semibold [&_ul]:list-disc [&_ul]:pl-5 [&_ol]:list-decimal [&_ol]:pl-5 [&_code]:rounded [&_code]:bg-slate-100 [&_code]:px-1 [&_pre]:overflow-x-auto [&_pre]:rounded-lg [&_pre]:bg-slate-100 [&_pre]:p-3" data-kb-body>{!! $html !!}</div>
        @if ($manage)
            <div class="mt-4 flex gap-2">
                <a class="pr-btn pr-btn-secondary pr-btn-sm" href="{{ route('admin.helpdesk.kb.edit', ['articleId' => $article->id]) }}">Edit</a>
                <form method="post" action="{{ route('admin.helpdesk.kb.delete', ['articleId' => $article->id]) }}" onsubmit="return confirm('Delete this article? This cannot be undone.')">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Delete</button></form>
            </div>
        @endif
    </article>
</x-helpdesk.page>
