<x-helpdesk.page title="Knowledge base" description="Answers technicians can link" help="Step-by-step answers technicians can link from a ticket. Create an article to add one.">
    <x-ui.card title="Articles" icon="book-open">
        <x-slot:actions>@if ($manage)<x-ui.button variant="primary" icon="plus" :href="route('admin.helpdesk.kb.create')">New article</x-ui.button>@endif</x-slot:actions>
        <form method="get" class="flex flex-wrap items-end gap-2"><label class="text-xs text-slate-600">Search<input class="pr-field" name="q" value="{{ $q }}" maxlength="100"></label><x-ui.button type="submit" icon="search">Search</x-ui.button></form>
        @if ($articles->isEmpty())
            <x-ui.empty class="mt-3" icon="book-open" title="No articles">@if ($manage)<span>Write the first article with New article.</span><x-ui.button variant="primary" icon="plus" :href="route('admin.helpdesk.kb.create')">New article</x-ui.button>@else<span>Nothing has been published yet.</span>@endif</x-ui.empty>
        @else
            {{-- Modern view only: the articles as books on shelves (partials/modern-desk/helpdesk-kb); it hides the classic list. --}}
            @include('partials.modern-desk.helpdesk-kb')
            <ul class="mt-3 divide-y divide-slate-100" data-kb-list>@foreach ($articles as $a)<li class="py-2"><a class="font-medium underline" href="{{ route('admin.helpdesk.kb.show', ['slug' => $a->slug]) }}"><span translate="no">{{ $a->title }}</span></a> @if ($a->status !== 'published')<x-ui.badge tone="warning" label="Draft" />@endif <span class="text-xs text-slate-600" translate="no">{{ $a->category }}</span></li>@endforeach</ul>
            <div class="mt-3">{{ $articles->links() }}</div>
        @endif
    </x-ui.card>
</x-helpdesk.page>
