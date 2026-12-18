@php
    use App\Support\Protection\ProtectionFormat;

    $statusTone = fn (string $status) => match ($status) { 'active' => 'emerald', 'retired' => 'slate', default => 'amber' };
@endphp
<x-protection.page title="Engine updates" description="The protection engine. DMS builds it itself.">
    @php
        $build = $engine['state'];
        $buildBusy = in_array($build['status'], ['requested', 'running'], true);
        $activeEngine = $engine['active'];
        $waitingEngine = $engine['waiting'];
        $canBuild = $engine['availability']['ok'];
        $builtHere = $activeEngine && $activeEngine->origin === \App\Services\Protection\EngineReleaseService::ORIGIN_SERVER_BUILD;
    @endphp
    @include('partials.modern-desk.protection-admin-strip', ['stats' => [
        ['label' => 'Engine', 'value' => $activeEngine ? $activeEngine->version : 'None', 'tone' => $buildBusy ? 'warn' : ($activeEngine ? 'ok' : 'warn'), 'hint' => $buildBusy ? 'A build is running' : ($build['status'] === 'failed' ? 'Last build failed' : null)],
        ['label' => 'Releases', 'value' => number_format($releases->total())],
        ['label' => 'Waiting for you', 'value' => $waitingEngine ? '1' : '0', 'tone' => $waitingEngine ? 'warn' : 'ok', 'hint' => $waitingEngine ? $waitingEngine->version : null],
    ]])
    <section class="rounded-2xl border p-5 shadow-sm {{ $buildBusy ? 'border-sky-200 bg-sky-50' : ($activeEngine ? 'border-emerald-200 bg-emerald-50' : ($build['status'] === 'failed' ? 'border-red-200 bg-red-50' : 'border-slate-200 bg-white')) }}" data-engine-card data-engine-state="{{ $buildBusy ? 'building' : ($activeEngine ? 'ready' : ($build['status'] === 'failed' ? 'failed' : 'missing')) }}" @if ($buildBusy) data-engine-poll="{{ route('admin.protection.releases.build-status') }}" @endif>
        @if ($buildBusy)
            <p class="flex items-center gap-2 text-base font-semibold text-sky-950"><span class="inline-block h-4 w-4 animate-spin rounded-full border-2 border-sky-300 border-t-sky-700" aria-hidden="true"></span> Building the engine @if ($build['version'])<span class="pr-mono" translate="no">{{ $build['version'] }}</span>@endif</p>
            <p class="mt-1 text-sm text-sky-900">It usually takes one to three minutes. This page updates by itself when it is ready.</p>
        @elseif ($activeEngine)
            <p class="text-base font-semibold text-emerald-950">The engine is ready: version <span class="pr-mono" translate="no">{{ $activeEngine->version }}</span></p>
            <p class="mt-1 text-sm text-emerald-900"><span>@if ($builtHere)Built by this server from its own source and kept up to date by itself after every DMS upgrade.@else Uploaded by hand. A newer engine built by this server waits until you choose it.@endif</span> <span>Nothing is installed on a PC until you choose Install on PCs.</span></p>
        @elseif ($build['status'] === 'failed')
            <p class="text-base font-semibold text-red-900">The engine could not be built</p>
            <p class="mt-1 text-sm text-red-800">{{ $build['message'] }}</p>
        @elseif ($canBuild)
            <p class="text-base font-semibold text-slate-900">No engine yet</p>
            <p class="mt-1 text-sm text-slate-600">DMS builds the engine by itself within a minute or two. You can also start it now.</p>
        @else
            <p class="text-base font-semibold text-slate-900">No engine yet</p>
            <p class="mt-1 text-sm text-slate-600"><span>This server cannot build the engine.</span> <span>{{ $engine['availability']['reason'] }}</span> <span>Upload a package by hand under Advanced.</span></p>
        @endif
        @error('engine_build')<p class="mt-2 text-sm font-medium text-red-800" role="alert">{{ $message }}</p>@enderror

        @if ($waitingEngine && $can['releases'])
            <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950" data-engine-waiting="{{ $waitingEngine->id }}">
                <div><p><span>A newer engine built by this server is ready:</span> <span class="pr-mono" translate="no">{{ $waitingEngine->version }}</span></p><p class="mt-1">The engine in use now was uploaded by hand, so it stays until you switch.</p></div>
                <form method="POST" action="{{ route('admin.protection.releases.activate', ['releaseId' => $waitingEngine->id]) }}">@csrf<button class="pr-btn pr-btn-primary pr-btn-sm">Use the new engine</button></form>
            </div>
        @endif

        @if ($can['releases'])
            <div class="mt-4 flex flex-wrap items-start gap-3">
                @if ($activeEngine)
                    <details class="min-w-[18rem] flex-1 rounded-xl border border-emerald-200 bg-white p-3" data-engine-install>
                        <summary class="pr-summary text-sm font-semibold text-slate-800">Install on PCs</summary>
                        <form method="POST" action="{{ route('admin.protection.actions.start') }}" class="mt-3 space-y-3">
                            @csrf
                            <input type="hidden" name="op" value="engine_install">
                            <input type="hidden" name="release_id" value="{{ $activeEngine->id }}">
                            <input type="hidden" name="return_to" value="{{ url()->full() }}">
                            @include('admin.protection.partials.target-picker', ['pickerId' => 'engine-card', 'groups' => $groups])
                            <p class="text-xs text-slate-600">The next page shows exactly which PCs get it and asks you to confirm. Try one PC first.</p>
                            <button type="submit" class="pr-btn pr-btn-caution">Review and install</button>
                        </form>
                    </details>
                @endif
                @if ($canBuild && ! $buildBusy)
                    <form method="POST" action="{{ route('admin.protection.releases.build') }}" data-engine-build-form>
                        @csrf
                        <button type="submit" class="pr-btn {{ $activeEngine ? 'pr-btn-secondary' : 'pr-btn-primary' }}">{{ $activeEngine ? 'Build again' : ($build['status'] === 'failed' ? 'Try again' : 'Build the engine now') }}</button>
                    </form>
                @endif
            </div>
        @endif

        @if ($build['log'] && ! $buildBusy && $build['status'] !== 'idle')
            <details class="mt-3 text-xs text-slate-700">
                <summary class="pr-summary cursor-pointer">Technical details of the last build</summary>
                <pre class="mt-2 max-h-64 overflow-auto whitespace-pre-wrap rounded-lg bg-slate-900 p-3 text-[11px] text-slate-100" translate="no">{{ $build['log'] }}</pre>
            </details>
        @endif
    </section>

    <details class="rounded-2xl border border-amber-300 bg-amber-50 p-5 text-sm text-amber-950" data-driver-notice>
        <summary class="pr-summary cursor-pointer text-base font-semibold">Native kernel driver: test-signed, lab only.</summary>
        <ul class="mt-2 list-disc space-y-1 pl-5">
            <li>The driver protects the other volumes of a PC.</li>
            <li>On newer builds it can also protect the system volume C: with a RAM or disk overlay.</li>
            <li>It is signed with a test certificate.</li>
            <li>It loads only on PCs where Windows test signing is turned on.</li>
            <li>A production-signed driver does not exist yet.</li>
            <li>Do not deploy it to PCs that cannot be put in test-signing mode.</li>
        </ul>
        <p class="mt-3 font-semibold">How it is installed</p>
        <ul class="mt-1 list-disc space-y-1 pl-5">
            <li>The driver is not registered or deployed on its own.</li>
            <li>It travels inside an engine release package, together with a small manifest file.</li>
            <li>It is installed together with the engine.</li>
            <li>This page reads the manifest when you register a package and shows the driver per release.</li>
            <li>It works on Windows 10 and 11, Pro and every other edition.</li>
            <li>For production it needs a driver signed through Microsoft Partner Center, which needs an EV certificate.</li>
            <li>An engine this server builds never contains the driver. A package with the driver is uploaded by hand under Advanced.</li>
        </ul>
    </details>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <x-ui.section title="Active releases" icon="rocket" />
        @forelse ($active as $release)
            <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-emerald-200 bg-emerald-50 p-3" data-active-release="{{ $release['id'] }}">
                <p class="font-semibold text-emerald-950"><span class="pr-mono" translate="no">{{ $release['version'] }}</span> <x-protection.badge tone="emerald">{{ $release['channel'] }}</x-protection.badge> <x-protection.badge>{{ $release['platform'] }}</x-protection.badge>@if ($release['driver'])<x-protection.badge :tone="$release['driver']['test_signed'] ? 'amber' : 'emerald'">driver {{ $release['driver']['version'] }}@if ($release['driver']['test_signed']) · test-signed: lab only @endif</x-protection.badge>@endif</p>
                <p class="text-sm text-emerald-900"><span>{{ number_format($release['installed_devices']) }} {{ \Illuminate\Support\Str::plural('device', $release['installed_devices']) }} report this version</span> · <span>activated</span> <span>{{ ProtectionFormat::ago($release['activated_at']) ?? 'never' }}</span></p>
            </div>
        @empty
            <x-protection.empty title="No release is active" class="mt-3">Register a release, then activate it to make it the one "latest" refers to for its channel and platform.</x-protection.empty>
        @endforelse
    </section>

    <details class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" @if ($filters !== []) open @endif data-release-filters>
        <summary class="pr-summary cursor-pointer text-sm font-semibold text-slate-700">Filter the list of versions</summary>
        <form method="GET" action="{{ route('admin.protection.releases') }}" class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <div>
                <label for="r-status" class="pr-label">Status</label>
                <select id="r-status" name="status" class="pr-field"><option value="">Any</option>@foreach (['draft', 'active', 'retired'] as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? null) === $status)>{{ $status }}</option>@endforeach</select>
            </div>
            <div>
                <label for="r-channel" class="pr-label">Channel</label>
                <select id="r-channel" name="channel" class="pr-field"><option value="">Any</option>@foreach ($channels as $channel)<option value="{{ $channel }}" @selected(($filters['channel'] ?? null) === $channel)>{{ $channel }}</option>@endforeach</select>
            </div>
            <div>
                <label for="r-platform" class="pr-label">Platform (operating system)</label>
                <select id="r-platform" name="platform" class="pr-field"><option value="">Any</option>@foreach ($platforms as $platform)<option value="{{ $platform }}" @selected(($filters['platform'] ?? null) === $platform)>{{ $platform }}</option>@endforeach</select>
            </div>
            <div class="flex items-end gap-2"><button type="submit" class="pr-btn pr-btn-primary">Apply filters</button><a href="{{ route('admin.protection.releases') }}" class="pr-btn pr-btn-secondary">Clear</a></div>
        </form>
    </details>

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <x-ui.section title="All engine versions" icon="package" />
            <p class="text-xs text-slate-500">@if ($releases->total() > 0)Showing {{ $releases->firstItem() }}-{{ $releases->lastItem() }} of {{ number_format($releases->total()) }}@else No releases @endif</p>
        </div>

        @if ($releases->total() === 0)
            <x-protection.empty title="{{ $filters === [] ? 'No engine release is registered' : 'No release matches these filters' }}">
                @if ($filters === [])@if ($can['releases'])DMS builds the engine by itself and lists it here. A package can also be uploaded by hand under Advanced.@else Someone with the protection.releases permission can register one.@endif @else Clear the filters to see every release.@endif
            </x-protection.empty>
        @else
            <div class="space-y-3">
                @foreach ($releases as $release)
                    <article class="rounded-xl border border-slate-200 bg-slate-50 p-4" data-release-row="{{ $release['id'] }}">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-semibold text-slate-900"><span class="pr-mono" translate="no">{{ $release['version'] }}</span>
                                    <x-protection.badge :tone="$statusTone($release['status'])">{{ $release['status'] }}</x-protection.badge>
                                    <x-protection.badge tone="indigo">{{ $release['channel'] }}</x-protection.badge>
                                    <x-protection.badge>{{ $release['platform'] }}</x-protection.badge></p>
                                <p class="mt-1 text-xs text-slate-600"><span translate="no">{{ $release['file_name'] }} · {{ ProtectionFormat::bytes($release['size_bytes']) }}</span> · SHA-256 <span class="pr-mono" translate="no" title="{{ $release['sha256'] }}">{{ ProtectionFormat::shortHash($release['sha256'], 16) }}...</span></p>
                                <p class="mt-1 text-xs text-slate-500"><span>Registered</span> <span translate="no">{{ ProtectionFormat::dateTime($release['created_at']) }}</span>@if ($release['activated_at']) · <span>activated</span> <span translate="no">{{ ProtectionFormat::dateTime($release['activated_at']) }}</span>@endif · <span>{{ number_format($release['installed_devices']) }} {{ \Illuminate\Support\Str::plural('device', $release['installed_devices']) }} report this version</span></p>
                                @if ($release['driver'])
                                    @php $driver = $release['driver']; @endphp
                                    <div class="mt-2 rounded-lg border {{ $driver['test_signed'] ? 'border-amber-300 bg-amber-50 text-amber-950' : 'border-emerald-200 bg-emerald-50 text-emerald-950' }} p-2 text-xs" data-release-driver>
                                        <p class="font-semibold">Bundled kernel driver
                                            @if ($driver['test_signed'])<x-protection.badge tone="amber" data-test-signed-badge>test-signed: lab only</x-protection.badge>@else<x-protection.badge tone="emerald">production-signed</x-protection.badge>@endif</p>
                                        <p class="mt-1" data-release-capabilities>Capabilities:
                                            @forelse ($driver['capabilities'] as $capability)<x-protection.badge class="pr-mono">{{ $capability }}</x-protection.badge>@empty<span class="text-slate-500">none listed in driver.json</span>@endforelse
                                            @if (in_array('system_volume', $driver['capabilities'], true))<x-protection.badge tone="sky">can protect C:</x-protection.badge>@endif</p>
                                        <p class="mt-1">Version <span class="pr-mono">{{ $driver['version'] ?? ProtectionFormat::EMPTY }}</span> · protocol {{ $driver['protocol_version'] ?? ProtectionFormat::EMPTY }} · signing {{ $driver['signing'] ?? ProtectionFormat::EMPTY }}@if ($driver['sys_sha256']) · .sys SHA-256 <span class="pr-mono" title="{{ $driver['sys_sha256'] }}">{{ ProtectionFormat::shortHash($driver['sys_sha256'], 16) }}...</span>@endif · {{ number_format($release['installed_driver_devices']) }} {{ \Illuminate\Support\Str::plural('device', $release['installed_driver_devices']) }} report this driver version</p>
                                    </div>
                                @else
                                    <p class="mt-1 text-xs text-slate-500" data-release-no-driver>No kernel driver bundled (no <span class="pr-mono">driver/driver.json</span> in the package).</p>
                                @endif
                                @if ($release['notes'])<p class="mt-1 text-xs italic text-slate-600">{{ $release['notes'] }}</p>@endif
                            </div>
                            @if ($can['releases'])
                                <div class="flex flex-wrap gap-1">
                                    @if ($release['status'] !== 'active')
                                        <form method="POST" action="{{ route('admin.protection.releases.activate', ['releaseId' => $release['id']]) }}" onsubmit="return confirm('Make this version the active release for its channel and platform? The release that is active now is retired.');">@csrf<button class="pr-btn pr-btn-primary pr-btn-sm">Activate</button></form>
                                    @endif
                                    @if ($release['status'] !== 'retired')
                                        <form method="POST" action="{{ route('admin.protection.releases.retire', ['releaseId' => $release['id']]) }}" onsubmit="return confirm('Retire this release? It can no longer be deployed.');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm">Retire</button></form>
                                    @endif
                                    @if ($release['status'] !== 'active')
                                        <form method="POST" action="{{ route('admin.protection.releases.destroy', ['releaseId' => $release['id']]) }}" onsubmit="return confirm('Delete this release and its file? This cannot be undone.');">@csrf @method('DELETE')<button class="pr-btn pr-btn-danger pr-btn-sm">Delete</button></form>
                                    @endif
                                </div>
                            @endif
                        </div>

                        @if ($can['releases'])
                            <div class="mt-3 grid gap-3 lg:grid-cols-2">
                                @if ($release['status'] !== 'retired')
                                    <details class="rounded-lg border border-slate-200 bg-white p-3">
                                        <summary class="pr-summary text-xs font-semibold text-slate-700">Deploy this release</summary>
                                        <form method="POST" action="{{ route('admin.protection.actions.start') }}" class="mt-3 space-y-3">
                                            @csrf
                                            <input type="hidden" name="op" value="engine_install">
                                            <input type="hidden" name="release_id" value="{{ $release['id'] }}">
                                            <input type="hidden" name="return_to" value="{{ url()->full() }}">
                                            @include('admin.protection.partials.target-picker', ['pickerId' => 'dp-'.$release['id'], 'groups' => $groups])
                                            <label class="flex items-start gap-2 text-xs text-slate-600"><input type="checkbox" name="force" value="1" class="mt-0.5 rounded border-slate-300"> <span>Install even on devices that already run this version</span></label>
                                            <button type="submit" class="pr-btn pr-btn-caution">Review deployment</button>
                                        </form>
                                    </details>
                                @endif
                                <details class="rounded-lg border border-slate-200 bg-white p-3">
                                    <summary class="pr-summary text-xs font-semibold text-slate-700">Edit notes or channel</summary>
                                    <form method="POST" action="{{ route('admin.protection.releases.update', ['releaseId' => $release['id']]) }}" class="mt-3 space-y-3">
                                        @csrf @method('PATCH')
                                        <div>
                                            <label for="rn-{{ $release['id'] }}" class="pr-label">Notes</label>
                                            <textarea id="rn-{{ $release['id'] }}" name="notes" rows="2" maxlength="2000" class="pr-field">{{ $release['notes'] }}</textarea>
                                        </div>
                                        <div>
                                            <label for="rc-{{ $release['id'] }}" class="pr-label">Channel @if ($release['status'] === 'active')<span class="font-normal text-slate-500">(an active release cannot change channel: retire it first)</span>@endif</label>
                                            <select id="rc-{{ $release['id'] }}" name="channel" class="pr-field" @disabled($release['status'] === 'active')>@foreach ($channels as $channel)<option value="{{ $channel }}" @selected($release['channel'] === $channel)>{{ $channel }}</option>@endforeach</select>
                                        </div>
                                        <button type="submit" class="pr-btn pr-btn-secondary">Save</button>
                                    </form>
                                </details>
                            </div>
                        @endif
                    </article>
                @endforeach
            </div>
            <div class="mt-4">{{ $releases->links('admin.protection.partials.pagination') }}</div>
        @endif
    </section>

    @if ($can['releases'])
        <details class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" @if ($errors->hasAny(['artifact', 'artifact_path', 'version', 'channel', 'platform'])) open @endif data-release-register>
            <summary class="pr-summary cursor-pointer font-semibold text-slate-900">Advanced: register an engine package by hand</summary>
            <p class="mt-2 text-sm text-slate-600">Only needed for a package DMS does not build itself, for example one with the test-signed kernel driver. A new release starts as a draft. The server computes the SHA-256 and the size itself; devices verify the hash before installing. If the zip contains <span class="pr-mono">driver/driver.json</span>, the bundled driver version, protocol and signing are read from it and shown on the release.</p>
            <form method="POST" action="{{ route('admin.protection.releases.store') }}" enctype="multipart/form-data" class="mt-4 space-y-4">
                @csrf
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <div><label for="nr-version" class="pr-label">Version (for example 1.2.3)</label><input id="nr-version" type="text" name="version" value="{{ old('version') }}" maxlength="64" class="pr-field pr-mono" required></div>
                    <div><label for="nr-channel" class="pr-label">Channel</label><select id="nr-channel" name="channel" class="pr-field">@foreach ($channels as $channel)<option value="{{ $channel }}" @selected(old('channel', 'stable') === $channel)>{{ $channel }}</option>@endforeach</select></div>
                    <div><label for="nr-platform" class="pr-label">Platform (operating system)</label><select id="nr-platform" name="platform" class="pr-field">@foreach ($platforms as $platform)<option value="{{ $platform }}" @selected(old('platform', 'windows-x64') === $platform)>{{ $platform }}</option>@endforeach</select></div>
                    <div><label for="nr-notes" class="pr-label">Notes (optional)</label><input id="nr-notes" type="text" name="notes" value="{{ old('notes') }}" maxlength="2000" class="pr-field"></div>
                </div>
                <div class="grid gap-4 lg:grid-cols-2">
                    <div class="rounded-xl border border-slate-200 p-3">
                        <label for="nr-file" class="pr-label">Upload the package</label>
                        <input id="nr-file" type="file" name="artifact" class="block w-full text-sm">
                        @php
                            // "0" means no PHP limit, an empty value means PHP reports none ("an unknown size" read as an error).
                            $phpLimit = fn (string $v): string => $v === '0' ? 'no limit' : ($v === '' ? 'not reported' : $v);
                        @endphp
                        <p class="pr-hint">The server accepts packages up to {{ $uploadLimits['service_max_mb'] }} MB. PHP limits on this server: file <span>{{ $phpLimit($uploadLimits['upload_max_filesize']) }}</span>, request <span>{{ $phpLimit($uploadLimits['post_max_size']) }}</span> (php.ini: upload_max_filesize, post_max_size); the smaller limit applies.</p>
                        @error('artifact')<p class="pr-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="rounded-xl border border-slate-200 p-3">
                        <label for="nr-path" class="pr-label">Or register a file already on the server</label>
                        <input id="nr-path" type="text" name="artifact_path" value="{{ old('artifact_path') }}" maxlength="500" placeholder="{{ $uploadLimits['directory'] }}/dms-freeze-1.2.3.zip" class="pr-field pr-mono text-xs">
                        <p class="pr-hint">The file must already be inside <span class="pr-mono">{{ $uploadLimits['directory'] }}</span> (copy large packages there). Anywhere else is refused.</p>
                        @error('artifact_path')<p class="pr-error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <button type="submit" class="pr-btn pr-btn-primary">Register release</button>
            </form>
        </details>
    @endif
    <script>
        (function () {
            var card = document.querySelector('[data-engine-poll]');
            if (!card || !window.fetch) { return; }
            var url = card.getAttribute('data-engine-poll');
            var tries = 0;
            var timer = setInterval(function () {
                tries++;
                if (tries > 200) { clearInterval(timer); return; }
                fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (data) {
                        if (data && data.status !== 'requested' && data.status !== 'running') { clearInterval(timer); window.location.reload(); }
                    })
                    .catch(function () {});
            }, 4000);
        })();
    </script>
</x-protection.page>
