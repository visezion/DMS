<x-admin-layout title="App catalog" heading="Software Packages">
    @php
        $input = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm';
        $appInitials = function (string $name): string {
            $words = preg_split('/[\s\-_.]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            return mb_strtoupper(count($words) > 1 ? mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1) : mb_substr(trim($name) !== '' ? trim($name) : '?', 0, 2));
        };
    @endphp
    <div class="swc-page space-y-5">
        {{-- Modern view: the catalog as a store shelf (its own title, search shelf and tiles; the classic header is hidden there). --}}
        @include('partials.modern-desk.software-catalog')
        <x-ui.page-header title="App catalog" description="Common apps, ready to deploy" icon="layout-grid">
            <x-ui.button :href="route('admin.packages')" icon="package">Back to packages</x-ui.button>
        </x-ui.page-header>

        @if (session('status'))<p class="rounded border border-green-300 bg-green-50 px-3 py-2 text-sm text-green-800">{{ session('status') }}</p>@endif
        @error('catalog')<p class="rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800">{{ $message }}</p>@enderror
        @error('winget_index')<p class="rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800">{{ $message }}</p>@enderror

        @if ($wingetIndex['enabled'])
            <section class="rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-700 swc-winget" data-winget-search>
                <h3 class="font-semibold text-slate-900">Search all winget apps</h3>
                <p class="mt-1">Every app in the public winget catalog. Click Add and the PCs install it with winget, from the vendor.</p>
                <p class="mt-1 text-xs text-slate-500">Free apps are ready to use. Paid apps (for example Microsoft 365 or Adobe Creative Cloud) install the same way; people then sign in with an account that has a license your organization owns.</p>
                <form method="GET" action="{{ route('admin.packages.catalog') }}" class="mt-3 flex flex-wrap items-center gap-2">
                    <input type="search" name="q" value="{{ $wingetQuery }}" maxlength="100" placeholder="App name, publisher or winget id" class="w-80 rounded-lg border border-slate-300 px-3 py-2 text-sm" aria-label="Search all winget apps" @disabled(! $wingetIndex['available'])>
                    <button class="rounded-lg bg-ink px-4 py-2 text-sm font-medium text-white" @disabled(! $wingetIndex['available'])>Search</button>
                </form>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-slate-500">
                    @if ($wingetIndex['available'])
                        <span>{{ number_format($wingetIndex['apps']) }} apps</span>
                        @if ($wingetIndex['synced_at'])<span>· <span>Updated</span> {{ \Carbon\Carbon::parse($wingetIndex['synced_at'])->diffForHumans() }}</span>@endif
                    @else
                        <span>The winget catalog has not been downloaded yet. It is downloaded automatically within the hour, or now:</span>
                    @endif
                    @if ($wingetIndex['error'])<span class="text-amber-700">· <span>Last update failed:</span> {{ $wingetIndex['error'] }}</span>@endif
                    @if (auth()->user()?->hasPermission('packages.write'))
                        <form method="POST" action="{{ route('admin.packages.catalog.winget-index') }}">
                            @csrf
                            <button class="rounded-full border border-slate-300 bg-white px-3 py-1 text-xs" data-winget-index-refresh>Update now</button>
                        </form>
                    @endif
                </div>

                @if ($wingetQuery !== '')
                    @if ($wingetResults === [])
                        <p class="mt-3 text-sm text-slate-500" data-winget-empty>No winget app matches your search.</p>
                    @else
                        <div class="mt-3 overflow-x-auto">
                            <table class="min-w-full text-sm" data-winget-results>
                                <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-4">App</th><th class="py-2 pr-4">winget id</th><th class="py-2 pr-4">Latest version</th><th class="py-2"></th></tr></thead>
                                <tbody class="divide-y divide-slate-100">
                                    @foreach ($wingetResults as $result)
                                        <tr>
                                            <td class="py-2 pr-4 font-medium text-slate-900" translate="no">{{ $result['name'] }}</td>
                                            <td class="py-2 pr-4 font-mono text-xs text-slate-600" translate="no">{{ $result['id'] }}</td>
                                            <td class="py-2 pr-4 text-xs text-slate-600" translate="no">{{ $result['version'] }}</td>
                                            <td class="py-2 text-right">
                                                @if ($result['package_id'])
                                                    <a href="{{ route('admin.packages.show', $result['package_id']) }}" class="inline-flex rounded-lg border border-green-300 bg-green-50 px-3 py-1.5 text-xs font-medium text-green-800">In your packages: open</a>
                                                @elseif (auth()->user()?->hasPermission('packages.write'))
                                                    <form method="POST" action="{{ route('admin.packages.catalog.winget') }}">
                                                        @csrf
                                                        <input type="hidden" name="winget_id" value="{{ $result['id'] }}">
                                                        <input type="hidden" name="name" value="{{ $result['name'] }}">
                                                        <input type="hidden" name="scope" value="machine">
                                                        <button class="rounded-lg bg-ink px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800" data-winget-add="{{ $result['id'] }}">Add</button>
                                                    </form>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if (count($wingetResults) >= 50)<p class="mt-2 text-xs text-slate-500">The first 50 matches are shown. Type more of the name to narrow it down.</p>@endif
                    @endif
                @endif
            </section>
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-700" data-catalog-intro>
            <p>Click Add and DMS creates the package for you: each PC then installs the app with winget, from the vendor, for the whole PC. Open the package afterwards to deploy it to devices or groups.</p>
            <p class="mt-1 text-xs text-slate-500">All apps here are free to use. Adding one accepts the vendor's license for your organization. The PCs need internet access and App Installer (winget), which Windows 10 and 11 include.</p>
            <div class="mt-3 flex flex-wrap items-center gap-2">
                <input type="search" placeholder="Search apps" class="w-64 rounded-lg border border-slate-300 px-3 py-2 text-sm" data-catalog-search aria-label="Search apps">
                <button type="button" class="rounded-full border border-slate-300 bg-white px-3 py-1 text-xs is-active" data-catalog-category="" aria-pressed="true">All</button>
                @foreach ($categories as $category)
                    <button type="button" class="rounded-full border border-slate-300 bg-white px-3 py-1 text-xs" data-catalog-category="{{ $category }}" aria-pressed="false">{{ $category }}</button>
                @endforeach
            </div>
        </section>

        <section class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3" data-catalog-grid>
            @foreach ($apps as $app)
                <article class="flex flex-col rounded-2xl border border-slate-200 bg-white p-4" data-catalog-app data-category="{{ $app['category'] }}" data-search="{{ strtolower($app['name'].' '.($app['publisher'] ?? '').' '.$app['winget_id']) }}">
                    <span class="mu-only swc-ico" aria-hidden="true" translate="no">{{ $appInitials($app['name']) }}</span>
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <p class="font-semibold text-slate-900" translate="no">{{ $app['name'] }}</p>
                            <p class="text-xs text-slate-500" translate="no">{{ $app['publisher'] ?? '' }}</p>
                        </div>
                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] text-slate-600">{{ $app['category'] }}</span>
                    </div>
                    <p class="mt-2 flex-1 text-sm text-slate-700">{{ $app['description'] ?? '' }}</p>
                    <p class="mt-2 font-mono text-[11px] text-slate-500" translate="no">{{ $app['winget_id'] }}</p>
                    <div class="mt-3">
                        @if ($app['package'])
                            <a href="{{ route('admin.packages.show', $app['package']->id) }}" class="inline-flex rounded-lg border border-green-300 bg-green-50 px-3 py-1.5 text-xs font-medium text-green-800" data-catalog-open>In your packages: open</a>
                        @elseif (auth()->user()?->hasPermission('packages.write'))
                            <form method="POST" action="{{ route('admin.packages.catalog.add') }}">
                                @csrf
                                <input type="hidden" name="key" value="{{ $app['key'] }}">
                                <button class="rounded-lg bg-ink px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800" data-catalog-add="{{ $app['key'] }}">Add</button>
                            </form>
                        @endif
                    </div>
                </article>
            @endforeach
        </section>
        <p class="hidden text-sm text-slate-500" data-catalog-empty>@if ($wingetIndex['enabled'])No app matches your search. Use "Search all winget apps" above, or add it by its winget id below.@else No app matches your search. Add it by its winget id below.@endif</p>

        @if (auth()->user()?->hasPermission('packages.write'))
            <form method="POST" action="{{ route('admin.packages.catalog.winget') }}" class="rounded-2xl border border-slate-200 bg-white p-4 text-sm" data-catalog-winget-form>
                @csrf
                <h3 class="font-semibold text-slate-900">Another app from winget</h3>
                <p class="mt-1 text-xs text-slate-500"><span>Find the id on winget.run, or on a PC with this command:</span> <code>winget search name</code></p>
                <p class="text-xs text-slate-500">It looks like Publisher.App, for example Mozilla.Firefox.</p>
                <div class="mt-3 grid gap-3 md:grid-cols-4">
                    <div><label class="text-xs uppercase text-slate-500" for="cw-id">winget id *</label><input id="cw-id" name="winget_id" required maxlength="128" value="{{ old('winget_id') }}" class="{{ $input }}" placeholder="Publisher.App"></div>
                    <div><label class="text-xs uppercase text-slate-500" for="cw-name">Name</label><input id="cw-name" name="name" maxlength="255" value="{{ old('name') }}" class="{{ $input }}"></div>
                    <div><label class="text-xs uppercase text-slate-500" for="cw-scope">Install for</label>
                        <select id="cw-scope" name="scope" class="{{ $input }}"><option value="machine">The whole PC</option><option value="user" @selected(old('scope') === 'user')>The signed-in user only</option></select></div>
                    <div class="flex items-end"><button class="rounded-lg bg-ink px-4 py-2 text-sm font-medium text-white">Add as package</button></div>
                </div>
                @error('winget_id')<p class="mt-2 text-xs text-red-700">{{ $message }}</p>@enderror
            </form>
        @endif
    </div>

    <script>
        (function () {
            const search = document.querySelector('[data-catalog-search]');
            const apps = Array.from(document.querySelectorAll('[data-catalog-app]'));
            const empty = document.querySelector('[data-catalog-empty]');
            let category = '';
            function apply() {
                const q = (search.value || '').trim().toLowerCase();
                let shown = 0;
                apps.forEach(function (card) {
                    const ok = (!q || card.dataset.search.includes(q)) && (!category || card.dataset.category === category);
                    card.classList.toggle('hidden', !ok);
                    if (ok) { shown++; }
                });
                empty.classList.toggle('hidden', shown > 0);
            }
            search.addEventListener('input', apply);
            const categoryButtons = Array.from(document.querySelectorAll('[data-catalog-category]'));
            categoryButtons.forEach(function (button) {
                button.addEventListener('click', function () {
                    category = button.dataset.catalogCategory;
                    categoryButtons.forEach(function (other) {
                        other.classList.toggle('is-active', other === button);
                        other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
                    });
                    apply();
                });
            });
        })();
    </script>
</x-admin-layout>
