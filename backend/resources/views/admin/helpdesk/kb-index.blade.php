<x-helpdesk.page title="Knowledge base" description="Answers technicians can link" help="Step-by-step answers technicians can link from a ticket. Create an article to add one.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <form method="get" class="flex flex-wrap items-end gap-2"><label class="text-xs text-slate-600">Search<input class="pr-field" name="q" value="{{ $q }}" maxlength="100"></label><button class="pr-btn pr-btn-secondary" type="submit">Search</button>@if ($manage)<a class="pr-btn" href="{{ route('admin.helpdesk.kb.create') }}">New article</a>@endif</form>
        @if ($articles->isEmpty())
            <x-protection.empty class="mt-3" title="No articles">@if ($manage)Write the first article with New article.@else Nothing has been published yet.@endif</x-protection.empty>
        @else
            <ul class="mt-3 divide-y divide-slate-100" data-kb-list>@foreach ($articles as $a)<li class="py-2"><a class="font-medium text-skyline underline" href="{{ route('admin.helpdesk.kb.show', ['slug' => $a->slug]) }}"><span translate="no">{{ $a->title }}</span></a> @if ($a->status !== 'published')<x-protection.badge tone="amber">Draft</x-protection.badge>@endif <span class="text-xs text-slate-600" translate="no">{{ $a->category }}</span></li>@endforeach</ul>
            <div class="mt-3">{{ $articles->links() }}</div>
        @endif
    </section>
</x-helpdesk.page>
