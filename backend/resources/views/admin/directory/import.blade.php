<x-admin-layout title="Import people" heading="Directory">
    @php $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm'; @endphp
    @include('admin.directory.partials.subnav', ['title' => 'Import people from a CSV file', 'description' => 'Add people from a CSV file', 'help' => 'Preview first: nothing changes until you choose "Import". People are matched by user name; people that come from a directory server are never changed by an import.'])

    <form method="POST" action="{{ route('admin.directory.users.import.run') }}" enctype="multipart/form-data" class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 grid gap-3">
        @csrf
        <p class="text-sm">The first row must name the columns. Only <strong>username</strong> is required. Known columns: <code>{{ implode(', ', $columns) }}</code>. Use "ou" for a unit path such as <code>/Campus/Lab 1</code> (created when missing).</p>
        <div><label class="text-xs uppercase text-slate-500" for="file">CSV file (up to 2 MB, 5000 people)</label><input id="file" type="file" name="file" accept=".csv,text/csv" class="{{ $inputClass }}"></div>
        <div><label class="text-xs uppercase text-slate-500" for="csv">...or paste the contents</label><textarea id="csv" name="csv" rows="6" class="{{ $inputClass }} font-mono">{{ old('csv', $csv ?? '') }}</textarea></div>
        <div class="flex gap-2">
            <button name="mode" value="preview" class="rounded bg-slate-100 text-slate-800 px-4 py-2 text-sm">Preview</button>
            <button name="mode" value="apply" class="rounded bg-skyline text-white px-4 py-2 text-sm">Import</button>
            <a href="{{ route('admin.directory.users.index') }}" class="rounded bg-slate-100 text-slate-700 px-4 py-2 text-sm">Back</a>
        </div>
    </form>

    @if($result)
        <div class="rounded-2xl bg-white border border-slate-200 p-4" data-import-result>
            <h3 class="font-semibold mb-2">{{ $result['applied'] ? 'Imported' : 'Preview (nothing changed yet)' }}</h3>
            <p class="text-sm">{{ $result['created'] }} to add, {{ $result['updated'] }} to update, {{ $result['skipped'] }} skipped.</p>
            @if($result['errors'])
                <ul class="mt-2 text-sm text-red-700 list-disc pl-5">@foreach(array_slice($result['errors'], 0, 50) as $e)<li>{{ $e }}</li>@endforeach</ul>
            @endif
        </div>
    @endif
</x-admin-layout>
