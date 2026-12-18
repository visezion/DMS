<x-admin-layout title="Import people" heading="Directory">
    @include('admin.directory.partials.subnav', ['title' => 'Import people from a CSV file', 'description' => 'Add people from a CSV file', 'help' => 'Preview first: nothing changes until you choose "Import". People are matched by user name; people that come from a directory server are never changed by an import.', 'icon' => 'upload'])
    @include('partials.modern-desk.directory-kit')
    @include('partials.modern-desk.directory-import')

    <div class="space-y-6" data-dir-classic>
        <x-ui.card title="CSV file" icon="upload">
            <form method="POST" action="{{ route('admin.directory.users.import.run') }}" enctype="multipart/form-data" class="grid gap-4">
                @csrf
                <p class="text-sm">The first row must name the columns. Only <strong>username</strong> is required. Known columns: <code>{{ implode(', ', $columns) }}</code>. Use "ou" for a unit path such as <code>/Site/Lab 1</code> (created when missing).</p>
                <div><label class="ds-label" for="file">CSV file (up to 2 MB, 5000 people)</label><input id="file" type="file" name="file" accept=".csv,text/csv" class="ds-input"></div>
                <div><label class="ds-label" for="csv">...or paste the contents</label><textarea id="csv" name="csv" rows="6" class="ds-input font-mono">{{ old('csv', $csv ?? '') }}</textarea></div>
                <div class="flex flex-wrap gap-2">
                    <x-ui.button type="submit" name="mode" value="preview" icon="search">Preview</x-ui.button>
                    <x-ui.button type="submit" name="mode" value="apply" variant="primary" icon="upload">Import</x-ui.button>
                    <x-ui.button variant="ghost" :href="route('admin.directory.users.index')">Back</x-ui.button>
                </div>
            </form>
        </x-ui.card>

        @if($result)
            <x-ui.card :title="$result['applied'] ? 'Imported' : 'Preview (nothing changed yet)'" icon="list-checks" data-import-result>
                <p class="text-sm">{{ $result['created'] }} to add, {{ $result['updated'] }} to update, {{ $result['skipped'] }} skipped.</p>
                @if($result['errors'])
                    <ul class="mt-2 text-sm text-red-700 list-disc pl-5">@foreach(array_slice($result['errors'], 0, 50) as $e)<li>{{ $e }}</li>@endforeach</ul>
                @endif
            </x-ui.card>
        @endif
    </div>
</x-admin-layout>
