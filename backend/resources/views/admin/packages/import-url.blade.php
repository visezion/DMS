<x-admin-layout title="Import from URL" heading="Software Packages">
    @php
        $input = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm';
        $status = $import['status'] ?? null;
        $facts = $import['inspection'] ?? [];
    @endphp
    <div class="swi-page space-y-5">
        {{-- Modern view: the guided import (its own title and three steps; the classic header is hidden there). --}}
        @include('partials.modern-desk.software-import')
        <x-ui.page-header title="Import from URL" description="Paste an installer's download link" icon="download">
            <x-ui.button :href="route('admin.packages')" icon="package">Back to packages</x-ui.button>
        </x-ui.page-header>

        @if (session('status'))<p class="rounded border border-green-300 bg-green-50 px-3 py-2 text-sm text-green-800">{{ session('status') }}</p>@endif
        @error('import')<p class="rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800">{{ $message }}</p>@enderror

        @if ($import === null)
            <form method="POST" action="{{ route('admin.packages.import.start') }}" class="rounded-2xl border border-slate-200 bg-white p-4 text-sm" data-import-start>
                @csrf
                <p class="text-slate-700">Paste the download link of an MSI or EXE installer from the vendor's website. DMS downloads it onto this server, checks it and suggests how to install it silently. PCs then download it from DMS, not from the vendor.</p>
                <label for="imp-url" class="mt-3 block text-xs uppercase text-slate-500">Download URL</label>
                <input id="imp-url" name="url" type="url" required maxlength="2000" value="{{ old('url') }}" placeholder="https://download.example.com/app-2.1-x64.msi" class="{{ $input }}">
                @error('url')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                <p class="mt-2 text-xs text-slate-500">Use a link to one fixed version where the vendor offers one: the package keeps exactly the file downloaded now.</p>
                <button class="mt-3 rounded-lg bg-ink px-4 py-2 text-sm font-medium text-white" data-import-submit>Download and check</button>
            </form>
        @elseif (in_array($status, ['queued', 'downloading'], true))
            <section class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900" data-import-status="{{ $status }}">
                <p class="font-semibold">Downloading and checking the installer...</p>
                <p class="mt-1 break-all text-xs" translate="no">{{ $import['url'] }}</p>
                <p class="mt-1 text-xs">This page updates by itself. Large installers can take a few minutes.</p>
            </section>
            <script>
                (function poll() {
                    fetch(@json(route('admin.packages.import.status', $import['id'])), { headers: { 'Accept': 'application/json' } })
                        .then(function (r) { return r.json(); })
                        .then(function (data) { if (data.status === 'queued' || data.status === 'downloading') { setTimeout(poll, 3000); } else { window.location.reload(); } })
                        .catch(function () { setTimeout(poll, 5000); });
                })();
            </script>
        @elseif ($status === 'failed')
            <section class="rounded-2xl border border-red-300 bg-red-50 p-4 text-sm text-red-900" data-import-status="failed">
                <p class="font-semibold">The download could not be used</p>
                <p class="mt-1">{{ $import['error'] ?? '' }}</p>
                <p class="mt-1 break-all text-xs" translate="no">{{ $import['url'] }}</p>
                <a href="{{ route('admin.packages.import.form') }}" class="mt-3 inline-flex rounded-lg border border-red-300 bg-white px-3 py-1.5 text-xs font-medium">Try another URL</a>
            </section>
        @else
            <section class="rounded-2xl border border-green-300 bg-green-50 p-4 text-sm text-green-900" data-import-status="ready">
                <p class="font-semibold">Downloaded and checked</p>
                <dl class="mt-2 grid gap-x-4 gap-y-1 text-xs sm:grid-cols-2">
                    <div><dt class="inline font-medium">File:</dt> <dd class="inline font-mono" translate="no">{{ $import['file_name'] }}</dd></div>
                    <div><dt class="inline font-medium">Size:</dt> <dd class="inline">{{ number_format(($import['size_bytes'] ?? 0) / 1048576, 1) }} MB</dd></div>
                    <div><dt class="inline font-medium">Installer type:</dt> <dd class="inline">{{ $facts['framework_label'] ?? 'Windows program (EXE), type not recognized' }}</dd></div>
                    <div class="sm:col-span-2"><dt class="inline font-medium">SHA-256:</dt> <dd class="inline break-all font-mono" translate="no">{{ $import['sha256'] }}</dd></div>
                </dl>
            </section>

            <form method="POST" action="{{ route('admin.packages.import.confirm', $import['id']) }}" class="rounded-2xl border border-slate-200 bg-white p-4 text-sm" data-import-confirm>
                @csrf
                <h3 class="font-semibold text-slate-900">Check, then create the package</h3>
                <div class="mt-3 grid gap-3 md:grid-cols-3 swi-group">
                    <div><label class="text-xs uppercase text-slate-500" for="ic-name">Name *</label><input id="ic-name" name="name" required maxlength="255" value="{{ old('name', $facts['name'] ?? '') }}" class="{{ $input }}"></div>
                    <div><label class="text-xs uppercase text-slate-500" for="ic-publisher">Publisher</label><input id="ic-publisher" name="publisher" maxlength="255" value="{{ old('publisher') }}" class="{{ $input }}"></div>
                    <div><label class="text-xs uppercase text-slate-500" for="ic-version">Version *</label><input id="ic-version" name="version" required maxlength="100" value="{{ old('version', $facts['version'] ?? '') }}" class="{{ $input }}"></div>
                    <div class="md:col-span-3">
                        <label class="text-xs uppercase text-slate-500" for="ic-silent">Silent install switches{{ ($facts['kind'] ?? '') === 'exe' ? ' *' : '' }}</label>
                        <input id="ic-silent" name="silent_args" maxlength="500" value="{{ old('silent_args', $facts['silent_args'] ?? '') }}" class="{{ $input }} font-mono">
                        <p class="mt-1 text-xs text-slate-500">
                            @if (! empty($facts['silent_args']))
                                Suggested for this installer type. Change them if the vendor documents others.
                            @else
                                The installer type was not recognized: enter the switches the vendor documents for a silent install.
                            @endif
                        </p>
                    </div>
                    <div><label class="text-xs uppercase text-slate-500" for="ic-dtype">Check that it is installed (optional)</label>
                        <select id="ic-dtype" name="detection_type" class="{{ $input }}"><option value="file">File</option><option value="product_code">MSI product code</option><option value="registry">Registry value</option><option value="version">File version</option></select></div>
                    <div class="md:col-span-2"><label class="text-xs uppercase text-slate-500" for="ic-dvalue">Detection value</label><input id="ic-dvalue" name="detection_value" maxlength="1000" value="{{ old('detection_value') }}" placeholder="C:\Program Files\App\app.exe" class="{{ $input }}"></div>
                </div>
                <p class="mt-2 text-xs text-slate-500">Without a detection value DMS judges the install by the installer's exit code.</p>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button class="rounded-lg bg-ink px-4 py-2 text-sm font-medium text-white" data-import-create>Create package</button>
                </div>
            </form>
            <form method="POST" action="{{ route('admin.packages.import.discard', $import['id']) }}">
                @csrf
                <button class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm text-slate-700" data-import-discard>Discard the download</button>
            </form>
        @endif
    </div>
</x-admin-layout>
