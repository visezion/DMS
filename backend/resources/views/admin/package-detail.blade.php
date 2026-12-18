<x-admin-layout title="Package Detail" heading="Package Detail">
    @php
        $type = (string) $package->package_type;
        $typeLabel = [
            'winget' => 'winget: installed from the vendor',
            'msi' => 'Windows Installer (MSI)',
            'exe' => 'Installer program (EXE)',
            'custom' => 'Installer program (EXE or MSI)',
            'config_file' => 'Configuration file',
            'archive_bundle' => 'ZIP archive',
        ][$type] ?? $type;
        $usesFile = $type !== 'winget';
        $accept = ['msi' => '.msi', 'exe' => '.exe', 'custom' => '.exe,.msi', 'archive_bundle' => '.zip'][$type] ?? '';
        $latestInstall = $latestVersion && is_array($latestVersion->install_args) ? $latestVersion->install_args : [];
        $latestUninstall = $latestVersion && is_array($latestVersion->uninstall_args) ? $latestVersion->uninstall_args : [];
        $prefill = fn (string $field, mixed $fallback = '') => old($field, $fallback);
        $size = fn ($bytes) => $bytes ? \Illuminate\Support\Number::fileSize((int) $bytes, 1) : null;
        $maxLabel = \Illuminate\Support\Number::fileSize($maxArtifactBytes, 0);
        $detectionType = (string) old('detection_type', $latestDetection['type'] ?? ($type === 'msi' ? 'product_code' : 'file'));
        $input = 'ds-input';
        $err = fn (string $field): string => $errors->has($field) ? ' border-red-500' : '';
        $statusTone = fn (?string $status): string => match ((string) $status) {
            'completed', 'success' => 'success',
            'failed', 'cancelled', 'canceled' => 'danger',
            'running', 'acked', 'dispatched' => 'info',
            default => 'neutral',
        };
        // Modern view: how each version's installs went (success / failed / waiting PCs), from the jobs and runs already loaded.
        $verRoll = [];
        foreach ($deploymentJobs as $rollJob) {
            if (! str_starts_with((string) $rollJob->job_type, 'install_')) { continue; }
            $rollVid = (string) (($rollJob->payload ?? [])['package_version_id'] ?? '');
            $rollRun = $runSummaryByJob[$rollJob->id] ?? null;
            $verRoll[$rollVid] ??= ['success' => 0, 'failed' => 0, 'pending' => 0, 'jobs' => 0];
            $verRoll[$rollVid]['jobs']++;
            $verRoll[$rollVid]['success'] += (int) ($rollRun->success_runs ?? 0);
            $verRoll[$rollVid]['failed'] += (int) ($rollRun->failed_runs ?? 0);
            $verRoll[$rollVid]['pending'] += (int) ($rollRun->pending_runs ?? 0);
        }
    @endphp
    <style>
        .pkg-page [hidden] { display: none !important; }
        .pkg-page details > summary { cursor: pointer; list-style: none; }
        .pkg-page details > summary::-webkit-details-marker { display: none; }
        .pkg-page .pkg-step { display: grid; grid-template-columns: 2rem minmax(0, 1fr); gap: .75rem; }
        .pkg-page .pkg-step__num { display: flex; height: 2rem; width: 2rem; align-items: center; justify-content: center; border-radius: 9999px; background: var(--ds-surface-2, #f1f5f9); font-weight: 600; font-size: .875rem; }
        .pkg-page .pkg-drop { border: 2px dashed #cbd5e1; border-radius: .75rem; padding: 1.25rem; text-align: center; transition: border-color .15s, background-color .15s; }
        .pkg-page .pkg-drop.is-over { border-color: #0284c7; background: #f0f9ff; }
        .pkg-page .pkg-chip { border: 1px solid #cbd5e1; border-radius: 9999px; padding: .125rem .625rem; font-size: .75rem; background: #fff; }
        .pkg-page .pkg-chip:hover { background: #f1f5f9; }
        .pkg-page .pkg-facts { display: grid; gap: .25rem .75rem; grid-template-columns: max-content minmax(0, 1fr); font-size: .8125rem; }
        .pkg-page .pkg-facts dt { color: #64748b; }
        .pkg-page .pkg-facts dd { min-width: 0; overflow-wrap: anywhere; }
        .pkg-page .pkg-choice { display: flex; flex-wrap: wrap; gap: .5rem; }
        .pkg-page .pkg-choice label { display: flex; align-items: center; gap: .375rem; border: 1px solid #cbd5e1; border-radius: .5rem; padding: .375rem .75rem; font-size: .875rem; cursor: pointer; }
        .pkg-page .pkg-choice label:has(input:checked) { border-color: #0284c7; background: #f0f9ff; }
        html[data-theme="dark"] .pkg-page .pkg-drop { border-color: var(--ds-border); }
        html[data-theme="dark"] .pkg-page .pkg-drop.is-over, html[data-theme="dark"] .pkg-page .pkg-choice label:has(input:checked) { background: var(--ds-surface-2, #1e293b); }
        html[data-theme="dark"] .pkg-page .pkg-chip { background: var(--ds-surface-2, #1e293b); border-color: var(--ds-border); color: inherit; }
        html[data-theme="dark"] .pkg-page .pkg-choice label { border-color: var(--ds-border); }
        .pkg-page .pkg-facts dd, .pkg-page code { overflow-wrap: anywhere; }
        @media (min-width: 768px) { .pkg-page .pkg-cols-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); } .pkg-page .pkg-cols-4 { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
    </style>

    <div class="pkg-page space-y-6">
        {{-- Modern view: the app-page hero and the rollout dock (the classic header, summary and counters below are hidden there). --}}
        @include('partials.modern-desk.software-detail')
        @include('partials.modern-desk.software-detail-sections')
        <x-ui.page-header :title="$package->name" :data-title="true" :description="$typeLabel" icon="package">
            <x-ui.button variant="ghost" icon="arrow-left" :href="route('admin.packages')">Back to Packages</x-ui.button>
            <x-ui.button variant="primary" icon="plus" href="#add-version">Add a version</x-ui.button>
        </x-ui.page-header>

        <x-ui.hero :tone="$runTotals['failed'] > 0 ? 'warning' : ($versions->count() === 0 ? 'neutral' : 'success')" :icon="$runTotals['failed'] > 0 ? 'triangle-alert' : ($versions->count() === 0 ? 'package' : 'circle-check')"
            :title="$versions->count() === 0 ? 'No version yet' : ($runTotals['failed'] > 0 ? 'Some installs failed' : 'Ready to install')"
            :text="$versions->count() === 0 ? 'Add the first version to start installing this package.' : ($runTotals['failed'] > 0 ? 'Open the install history below to see which PCs failed.' : 'Open Install on PCs under a version to send it to a PC, a group or every PC.')" data-package-summary>
            @if ($versions->count() === 0)<x-ui.button variant="primary" icon="plus" href="#add-version">Add a version</x-ui.button>@endif
        </x-ui.hero>

        <section class="ds-stats" aria-label="Package summary">
            <x-ui.stat label="Versions" :value="$versions->count()" icon="layers" />
            <x-ui.stat label="Successful installs" :value="$runTotals['success']" icon="circle-check" />
            <x-ui.stat label="Failed installs" :value="$runTotals['failed']" icon="circle-x" :tone="$runTotals['failed'] > 0 ? 'danger' : null" />
            <x-ui.stat label="Waiting" :value="$runTotals['pending']" icon="clock" />
        </section>

        {{-- Versions: what each one installs, how DMS checks it, and "Install on PCs". --}}
        <x-ui.card title="Versions" description="The newest version is at the top. Open Install on PCs to send a version to a PC, a group or every PC." icon="layers">
            <div class="space-y-4">
                @forelse($versions as $version)
                    @php
                        $file = $filesByVersion[$version->id] ?? null;
                        $deployHere = (string) old('deploy_version') === (string) $version->id;
                        $vInstall = is_array($version->install_args) ? $version->install_args : [];
                        $vUninstall = is_array($version->uninstall_args) ? $version->uninstall_args : [];
                        $vDetection = \App\Services\Packages\PackagePayloadBuilder::normalizeDetectionRule(is_array($version->detection_rules) ? $version->detection_rules : []);
                        $fromLink = $file && preg_match('/^https?:\/\//i', (string) $file->source_uri) === 1;
                        $scope = $deployHere ? (string) old('target_scope', 'device') : 'device';
                    @endphp
                    <article id="version-{{ $version->id }}" class="rounded-xl border border-slate-200 p-4" data-version>
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-base font-semibold text-slate-900">
                                    <span translate="no">{{ \App\Support\Admin\PackageVersionLabel::format($version->version) }}</span>
                                    @if ($loop->first)<x-ui.badge tone="success" icon="sparkles">Newest</x-ui.badge>@endif
                                    @if ($version->channel && $version->channel !== 'stable')<x-ui.badge tone="info"><span translate="no">{{ $version->channel }}</span></x-ui.badge>@endif
                                </p>
                                <p class="text-xs text-slate-500"><span>Added</span> {{ $version->created_at?->isoFormat('YYYY-MM-DD HH:mm') }}</p>
                            </div>
                            <form method="POST" action="{{ route('admin.packages.versions.delete', [$package->id, $version->id]) }}" onsubmit="return confirm('Delete this version and its file? PCs that have it get an uninstall job.');">
                                @csrf
                                @method('DELETE')
                                <x-ui.button size="sm" variant="ghost" icon="trash-2" type="submit">Delete version</x-ui.button>
                            </form>
                        </div>

                        @php $roll = $verRoll[(string) $version->id] ?? null; @endphp
                        @if ($roll)
                            {{-- Modern view: where this version went and how it did. --}}
                            <div class="mu-only swd-roll" data-version-rollout>
                                <div class="swd-roll__bar" role="img" aria-label="{{ \App\Support\Admin\UiText::t('Rollout') }}">
                                    @if ($roll['success'] > 0)<span class="is-ok" style="flex-grow: {{ $roll['success'] }}"></span>@endif
                                    @if ($roll['pending'] > 0)<span class="is-warn" style="flex-grow: {{ $roll['pending'] }}"></span>@endif
                                    @if ($roll['failed'] > 0)<span class="is-bad" style="flex-grow: {{ $roll['failed'] }}"></span>@endif
                                    @if (($roll['success'] + $roll['failed'] + $roll['pending']) === 0)<span class="is-none" style="flex-grow: 1"></span>@endif
                                </div>
                                <p class="swd-roll__text">
                                    <span class="is-ok"><span>Succeeded:</span> <b translate="no">{{ $roll['success'] }}</b></span>
                                    <span class="is-bad"><span>Failed:</span> <b translate="no">{{ $roll['failed'] }}</b></span>
                                    <span class="is-warn"><span>Waiting:</span> <b translate="no">{{ $roll['pending'] }}</b></span>
                                </p>
                            </div>
                        @endif

                        <dl class="pkg-facts mt-3">
                            <dt>Installer</dt>
                            <dd>
                                @if ($type === 'winget')
                                    <span>winget downloads it from the vendor:</span> <code translate="no">{{ $vInstall['winget_id'] ?? $package->slug }}</code>
                                    @if (! empty($vInstall['scope']))<span class="text-slate-500">({{ ($vInstall['scope'] ?? '') === 'user' ? 'for the signed-in person' : 'for the whole PC' }})</span>@endif
                                @elseif ($file)
                                    <code translate="no">{{ $file->file_name }}</code>
                                    @if ($size($file->size_bytes))<span class="text-slate-500" translate="no">{{ $size($file->size_bytes) }}</span>@endif
                                    <span class="text-slate-500">{{ $fromLink ? '(downloaded from its link)' : '(uploaded to DMS)' }}</span>
                                @else
                                    <span class="text-amber-700">No file yet: this version cannot be installed. Delete it and add the version again with its file.</span>
                                @endif
                            </dd>
                            @if (in_array($type, ['exe', 'custom'], true))
                                <dt>Silent switches</dt><dd><code translate="no">{{ $vInstall['silent_args'] ?? '/S' }}</code></dd>
                            @elseif ($type === 'msi')
                                <dt>MSI options</dt><dd><code translate="no">{{ $vInstall['msi_args'] ?? '/qn /norestart' }}</code></dd>
                            @elseif ($type === 'archive_bundle')
                                <dt>Extracted to</dt><dd><code translate="no">{{ $vInstall['extract_to'] ?? $vInstall['target_dir'] ?? $vInstall['install_dir'] ?? '-' }}</code></dd>
                            @elseif ($type === 'config_file')
                                <dt>Copied to</dt><dd><code translate="no">{{ $vInstall['config_target_path'] ?? '-' }}</code></dd>
                            @endif
                            <dt>DMS checks</dt>
                            <dd>
                                @switch($vDetection['type'] ?? '')
                                    @case('file')<span>this file exists:</span> <code translate="no">{{ $vDetection['path'] }}</code>@break
                                    @case('product_code')<span>this MSI product is installed:</span> <code translate="no">{{ $vDetection['product_code'] }}</code>@break
                                    @case('registry')<span>this registry value is set:</span> <code translate="no">{{ $vDetection['path'] }} | {{ $vDetection['name'] }} = {{ $vDetection['expected'] }}</code>@break
                                    @case('version')<span>this file has at least version</span> <code translate="no">{{ $vDetection['min_version'] }}</code>: <code translate="no">{{ $vDetection['path'] }}</code>@break
                                    @default<span class="text-amber-700">No check is set: DMS trusts the installer's exit code.</span>
                                @endswitch
                            </dd>
                            @php
                                $uninstallText = $vUninstall['uninstall_command'] ?? $vUninstall['command'] ?? null;
                                if ($type === 'msi') { $uninstallText ??= $vUninstall['product_code'] ?? (($vDetection['type'] ?? '') === 'product_code' ? $vDetection['product_code'] : null); }
                                if ($type === 'archive_bundle') { $uninstallText ??= $vUninstall['remove_path'] ?? ($vInstall['extract_to'] ?? null); }
                            @endphp
                            <dt>Uninstall</dt>
                            <dd>
                                @if ($type === 'winget' && ! $uninstallText)<span>winget removes it.</span>
                                @elseif ($uninstallText)<code translate="no">{{ $uninstallText }}</code>
                                @else<span class="text-slate-500">DMS works out the uninstall command from the PC when it is needed.</span>@endif
                            </dd>
                        </dl>

                        @if ($type === 'winget' || $file)
                            <details class="mt-3 rounded-lg border border-slate-200" @if($deployHere) open @endif>
                                <summary class="flex items-center gap-2 px-3 py-2 text-sm font-medium text-sky-800"><x-icon name="download" :size="16" /><span>Install on PCs</span></summary>
                                <form method="POST" action="{{ route('admin.packages.versions.deploy', $version->id) }}" class="deploy-form grid gap-3 border-t border-slate-200 p-3" data-deploy-form>
                                    @csrf
                                    <input type="hidden" name="deploy_version" value="{{ $version->id }}">
                                    <fieldset>
                                        <legend class="mb-1 text-sm font-medium text-slate-700">Where</legend>
                                        <div class="pkg-choice">
                                            <label><input type="radio" name="target_scope" value="device" @checked($scope === 'device')> <span>One PC</span></label>
                                            <label><input type="radio" name="target_scope" value="group" @checked($scope === 'group')> <span>A group</span></label>
                                            <label><input type="radio" name="target_scope" value="all" @checked($scope === 'all')> <span>Every PC</span></label>
                                        </div>
                                        @if($deployHere)@error('target_scope')<p class="mt-1 text-xs text-red-700" role="alert">{{ $message }}</p>@enderror @endif
                                    </fieldset>
                                    <div class="grid gap-2 pkg-cols-2" data-target-pick>
                                        <label class="block text-sm text-slate-700"><span>Find</span>
                                            <input type="search" class="{{ $input }}" placeholder="Type a name..." autocomplete="off" data-target-search>
                                        </label>
                                        <label class="block text-sm text-slate-700"><span>PC or group</span>
                                            <select name="target_id" class="deploy-target-id {{ $input }}{{ $deployHere ? $err('target_id') : '' }}" data-target-select>
                                                <option value="" data-kind="none">Choose...</option>
                                                @foreach($devices as $device)
                                                    <option value="{{ $device->id }}" data-kind="device" translate="no" @selected($deployHere && old('target_id') === $device->id)>{{ $device->hostname }}</option>
                                                @endforeach
                                                @foreach($groups as $group)
                                                    <option value="{{ $group->id }}" data-kind="group" translate="no" @selected($deployHere && old('target_id') === $group->id)>{{ $group->name }}</option>
                                                @endforeach
                                            </select>
                                            @if($deployHere)@error('target_id')<p class="mt-1 text-xs text-red-700" role="alert">{{ $message }}</p>@enderror @endif
                                        </label>
                                    </div>
                                    <p class="text-sm text-amber-800" data-all-note hidden>Every PC that DMS manages gets this version.</p>
                                    <details @if($deployHere && ($errors->has('priority') || $errors->has('stagger_seconds') || $errors->has('expires_hours') || $errors->has('public_base_url'))) open @endif>
                                        <summary class="text-sm text-slate-600 underline">More options</summary>
                                        <div class="mt-2 grid gap-3 pkg-cols-2">
                                            <label class="block text-sm text-slate-700"><span>Priority</span>
                                                <input name="priority" type="number" min="1" max="1000" value="{{ $deployHere ? old('priority', 100) : 100 }}" class="{{ $input }}{{ $deployHere ? $err('priority') : '' }}">
                                                <span class="ds-help">Higher numbers go first when a PC has several jobs.</span>
                                                @if($deployHere)@error('priority')<span class="mt-1 block text-xs text-red-700" role="alert">{{ $message }}</span>@enderror @endif
                                            </label>
                                            <label class="block text-sm text-slate-700"><span>Wait between PCs (seconds)</span>
                                                <input name="stagger_seconds" type="number" min="0" max="3600" value="{{ $deployHere ? old('stagger_seconds', 0) : 0 }}" class="{{ $input }}{{ $deployHere ? $err('stagger_seconds') : '' }}">
                                                <span class="ds-help">Spreads a large rollout so not every PC downloads at once.</span>
                                                @if($deployHere)@error('stagger_seconds')<span class="mt-1 block text-xs text-red-700" role="alert">{{ $message }}</span>@enderror @endif
                                            </label>
                                            <label class="block text-sm text-slate-700"><span>Download link valid for (hours)</span>
                                                <input name="expires_hours" type="number" min="1" max="168" value="{{ $deployHere ? old('expires_hours', 24) : 24 }}" class="{{ $input }}{{ $deployHere ? $err('expires_hours') : '' }}">
                                                @if($deployHere)@error('expires_hours')<span class="mt-1 block text-xs text-red-700" role="alert">{{ $message }}</span>@enderror @endif
                                            </label>
                                            <label class="block text-sm text-slate-700"><span>Server address PCs download from</span>
                                                <input name="public_base_url" value="{{ $deployHere ? old('public_base_url', $defaultPublicBase ?? '') : ($defaultPublicBase ?? '') }}" class="{{ $input }}{{ $deployHere ? $err('public_base_url') : '' }}">
                                                @if($deployHere)@error('public_base_url')<span class="mt-1 block text-xs text-red-700" role="alert">{{ $message }}</span>@enderror @endif
                                            </label>
                                        </div>
                                    </details>
                                    @if($deployHere)@error('package_deploy')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror @endif
                                    <div><x-ui.button variant="primary" icon="download" type="submit">Install now</x-ui.button></div>
                                </form>
                            </details>
                        @endif
                    </article>
                @empty
                    <x-ui.empty title="No versions yet" text="Add the first version below: its installer file and how DMS checks that it is installed." icon="layers">
                        <x-ui.button variant="primary" icon="plus" href="#add-version">Add a version</x-ui.button>
                    </x-ui.empty>
                @endforelse
            </div>
        </x-ui.card>

        {{-- Add a version: numbered steps, the file with a real progress bar, plain install fields, JSON only under Advanced. --}}
        <x-ui.card id="add-version" title="Add a version" :description="$latestVersion ? 'The fields start with the settings of the newest version: change what is different.' : 'Four short steps. Only the version and how DMS checks the app are required.'" icon="plus">
            @error('package_version')<x-ui.alert tone="danger">{{ $message }}</x-ui.alert>@enderror
            <form id="package-version-upload-form" method="POST" action="{{ route('admin.packages.versions.create', $package->id) }}" enctype="multipart/form-data" class="grid gap-6" novalidate data-max-bytes="{{ $maxArtifactBytes }}" data-uses-file="{{ $usesFile ? '1' : '0' }}">
                @csrf
                <p class="hidden text-sm text-red-700" role="alert" data-form-error></p>

                <div class="pkg-step">
                    <span class="pkg-step__num" aria-hidden="true">1</span>
                    <div class="grid gap-3 pkg-cols-2">
                        <label class="block text-sm font-medium text-slate-700"><span>Version number</span>
                            <input name="version" value="{{ old('version') }}" placeholder="e.g. 8.7.0" required class="{{ $input }}{{ $err('version') }}">
                            <span class="ds-help">As the vendor writes it. The newest version is shown first.</span>
                            @error('version')<span class="ds-error" role="alert">{{ $message }}</span>@enderror
                            <span class="ds-error" role="alert" data-error-for="version" hidden></span>
                        </label>
                    </div>
                </div>

                @if ($usesFile)
                    <div class="pkg-step">
                        <span class="pkg-step__num" aria-hidden="true">2</span>
                        <div class="grid gap-3">
                            <p class="text-sm font-medium text-slate-700">{{ $type === 'archive_bundle' ? 'The ZIP archive' : ($type === 'config_file' ? 'The configuration file' : 'The installer file') }}</p>
                            <div class="pkg-choice" role="radiogroup" aria-label="Where the file comes from">
                                <label><input type="radio" name="file_source" value="upload" @checked(! old('source_uri'))> <span>Upload a file</span></label>
                                <label><input type="radio" name="file_source" value="link" @checked((bool) old('source_uri'))> <span>Download link</span></label>
                            </div>
                            <div data-source="upload">
                                <label class="pkg-drop block" data-drop>
                                    <x-icon name="upload" :size="24" class="mx-auto text-slate-400" />
                                    <span class="mt-1 block text-sm"><span class="font-medium text-sky-700">Choose a file</span> <span>or drag it here</span></span>
                                    <span class="block text-xs text-slate-500"><span>Up to</span> <span translate="no">{{ $maxLabel }}</span>@if ($accept)<span>.</span> <span>File type:</span> <span translate="no">{{ str_replace(',', ', ', $accept) }}</span>@endif</span>
                                    <input name="artifact" type="file" class="sr-only" @if($accept) accept="{{ $accept }}" @endif data-file-input>
                                    <span class="mt-2 block text-sm font-medium text-slate-900" translate="no" data-file-name></span>
                                </label>
                                @error('artifact')<p class="ds-error" role="alert">{{ $message }}</p>@enderror
                                <p class="ds-error" role="alert" data-error-for="artifact" hidden></p>
                            </div>
                            <div class="grid gap-3" data-source="link" hidden>
                                <label class="block text-sm text-slate-700"><span>Download link</span>
                                    <span class="mt-1 flex gap-2">
                                        <input id="source-uri-input" name="source_uri" value="{{ old('source_uri') }}" placeholder="https://..." class="{{ $input }}{{ $err('source_uri') }}">
                                        <x-ui.button id="fetch-sha256-btn" size="sm" type="button">Get checksum</x-ui.button>
                                    </span>
                                    <span class="ds-help">PCs download the file from this link. DMS downloads it once to compute its SHA-256 checksum.</span>
                                    @error('source_uri')<span class="ds-error" role="alert">{{ $message }}</span>@enderror
                                    <span class="ds-error" role="alert" data-error-for="source_uri" hidden></span>
                                </label>
                                <p id="fetch-sha256-status" class="text-xs text-slate-500" role="status"></p>
                                <label class="block text-sm text-slate-700"><span>SHA-256 checksum</span>
                                    <input id="sha256-input" name="sha256" value="{{ old('sha256') }}" placeholder="64 characters" class="{{ $input }}{{ $err('sha256') }}" translate="no">
                                    @error('sha256')<span class="ds-error" role="alert">{{ $message }}</span>@enderror
                                    <span class="ds-error" role="alert" data-error-for="sha256" hidden></span>
                                </label>
                            </div>
                        </div>
                    </div>
                @endif

                <div class="pkg-step">
                    <span class="pkg-step__num" aria-hidden="true">{{ $usesFile ? 3 : 2 }}</span>
                    <div class="grid gap-3">
                        <p class="text-sm font-medium text-slate-700">How it installs and uninstalls</p>
                        @if ($type === 'winget')
                            <div class="grid gap-3 pkg-cols-2">
                                <label class="block text-sm text-slate-700"><span>winget ID</span>
                                    <input name="winget_id" value="{{ $prefill('winget_id', $latestInstall['winget_id'] ?? $package->slug) }}" placeholder="e.g. 7zip.7zip" class="{{ $input }}{{ $err('winget_id') }}" translate="no">
                                    @error('winget_id')<span class="ds-error" role="alert">{{ $message }}</span>@enderror
                                    <span class="ds-error" role="alert" data-error-for="winget_id" hidden></span>
                                </label>
                                <label class="block text-sm text-slate-700"><span>Install for</span>
                                    <select name="winget_scope" class="{{ $input }}">
                                        <option value="machine" @selected($prefill('winget_scope', $latestInstall['scope'] ?? 'machine') === 'machine')>The whole PC</option>
                                        <option value="user" @selected($prefill('winget_scope', $latestInstall['scope'] ?? 'machine') === 'user')>The signed-in person</option>
                                    </select>
                                </label>
                            </div>
                            <label class="block text-sm text-slate-700"><span>Uninstall command (optional)</span>
                                <input name="uninstall_command" value="{{ $prefill('uninstall_command', $latestUninstall['uninstall_command'] ?? '') }}" placeholder="Empty: winget removes it" class="{{ $input }}{{ $err('uninstall_command') }}" translate="no">
                                <span class="ds-help">Only when winget's own uninstall leaves the app on the PC: the vendor's silent uninstaller.</span>
                            </label>
                        @elseif (in_array($type, ['exe', 'custom'], true))
                            <label class="block text-sm text-slate-700"><span>Silent install switches</span>
                                <input name="silent_args" value="{{ $prefill('silent_args', $latestInstall['silent_args'] ?? '/S') }}" class="{{ $input }}{{ $err('silent_args') }}" translate="no" data-switches>
                                <span class="ds-help">They make the installer run without questions. Common ones:</span>
                                <span class="mt-1 flex flex-wrap gap-1.5">
                                    <button type="button" class="pkg-chip" data-switch="/S"><span translate="no">/S</span> <span>NSIS</span></button>
                                    <button type="button" class="pkg-chip" data-switch="/VERYSILENT /SUPPRESSMSGBOXES /NORESTART"><span>Inno Setup</span></button>
                                    <button type="button" class="pkg-chip" data-switch="/quiet /norestart"><span>WiX or Burn</span></button>
                                    <button type="button" class="pkg-chip" data-switch='/s /v"/qn"'><span>InstallShield</span></button>
                                </span>
                                @error('silent_args')<span class="ds-error" role="alert">{{ $message }}</span>@enderror
                            </label>
                            <label class="block text-sm text-slate-700"><span>Uninstall command (optional)</span>
                                <input name="uninstall_command" value="{{ $prefill('uninstall_command', $latestUninstall['uninstall_command'] ?? $latestUninstall['command'] ?? '') }}" placeholder="e.g. &quot;C:\Program Files\App\uninstall.exe&quot; /S" class="{{ $input }}{{ $err('uninstall_command') }}" translate="no">
                                <span class="ds-help">Empty: DMS finds the app's own uninstaller on the PC when it is needed.</span>
                            </label>
                        @elseif ($type === 'msi')
                            <div class="grid gap-3 pkg-cols-2">
                                <label class="block text-sm text-slate-700"><span>MSI options</span>
                                    <input name="msi_args" value="{{ $prefill('msi_args', $latestInstall['msi_args'] ?? '/qn /norestart') }}" class="{{ $input }}{{ $err('msi_args') }}" translate="no">
                                    <span class="ds-help">/qn installs without questions. Add properties the vendor documents, for example ALLUSERS=1.</span>
                                </label>
                                <label class="block text-sm text-slate-700"><span>Product code for uninstall (optional)</span>
                                    <input name="product_code" value="{{ $prefill('product_code', $latestUninstall['product_code'] ?? '') }}" placeholder="{XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX}" class="{{ $input }}{{ $err('product_code') }}" translate="no">
                                    <span class="ds-help">Empty: DMS uses the product code from step 4 when that is how it checks the app.</span>
                                    @error('product_code')<span class="ds-error" role="alert">{{ $message }}</span>@enderror
                                    <span class="ds-error" role="alert" data-error-for="product_code" hidden></span>
                                </label>
                            </div>
                        @elseif ($type === 'archive_bundle')
                            <input type="hidden" name="archive_options" value="1">
                            <div class="grid gap-3 pkg-cols-2">
                                <label class="block text-sm text-slate-700"><span>Extract to this folder</span>
                                    <input name="extract_to" value="{{ $prefill('extract_to', $latestInstall['extract_to'] ?? '') }}" placeholder="e.g. C:\Apps\MyApp" class="{{ $input }}{{ $err('extract_to') }}" translate="no">
                                    @error('extract_to')<span class="ds-error" role="alert">{{ $message }}</span>@enderror
                                    <span class="ds-error" role="alert" data-error-for="extract_to" hidden></span>
                                </label>
                                <label class="block text-sm text-slate-700"><span>Run after extracting (optional)</span>
                                    <input name="post_install_command" value="{{ $prefill('post_install_command', $latestInstall['post_install_command'] ?? '') }}" placeholder="e.g. powershell -File C:\Apps\MyApp\setup.ps1" class="{{ $input }}" translate="no">
                                </label>
                            </div>
                            <div class="flex flex-wrap gap-4 text-sm text-slate-700">
                                <label class="flex items-center gap-2"><input type="checkbox" name="clean_target" value="1" @checked((bool) $prefill('clean_target', $latestInstall['clean_target'] ?? false))> <span>Empty the folder first</span></label>
                                <label class="flex items-center gap-2"><input type="checkbox" name="strip_top_level" value="1" @checked((bool) $prefill('strip_top_level', $latestInstall['strip_top_level'] ?? false))> <span>Skip the top folder inside the ZIP</span></label>
                            </div>
                            <div class="grid gap-3 pkg-cols-2">
                                <label class="block text-sm text-slate-700"><span>Folder to remove on uninstall (optional)</span>
                                    <input name="remove_path" value="{{ $prefill('remove_path', $latestUninstall['remove_path'] ?? '') }}" placeholder="Empty: the folder above" class="{{ $input }}" translate="no">
                                </label>
                                <label class="block text-sm text-slate-700"><span>Uninstall command (optional)</span>
                                    <input name="uninstall_command" value="{{ $prefill('uninstall_command', $latestUninstall['uninstall_command'] ?? $latestUninstall['command'] ?? '') }}" class="{{ $input }}" translate="no">
                                </label>
                            </div>
                        @elseif ($type === 'config_file')
                            <label class="block text-sm text-slate-700"><span>Copy it to</span>
                                <input name="config_target_path" value="{{ $prefill('config_target_path', $latestInstall['config_target_path'] ?? '') }}" placeholder="e.g. C:\ProgramData\Vendor\appsettings.json" class="{{ $input }}{{ $err('config_target_path') }}" required translate="no">
                                @error('config_target_path')<span class="ds-error" role="alert">{{ $message }}</span>@enderror
                                <span class="ds-error" role="alert" data-error-for="config_target_path" hidden></span>
                            </label>
                            <div class="grid gap-3 pkg-cols-2">
                                <label class="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="backup_existing" value="1" @checked((bool) $prefill('backup_existing', $latestInstall['backup_existing'] ?? true))> <span>Keep the old file as .bak</span></label>
                                <label class="block text-sm text-slate-700"><span>Restart this service afterwards (optional)</span>
                                    <input name="restart_service" value="{{ $prefill('restart_service', $latestInstall['restart_service'] ?? '') }}" placeholder="e.g. Spooler" class="{{ $input }}" translate="no">
                                </label>
                            </div>
                        @endif
                    </div>
                </div>

                <div class="pkg-step">
                    <span class="pkg-step__num" aria-hidden="true">{{ $usesFile ? 4 : 3 }}</span>
                    <div class="grid gap-3">
                        <p class="text-sm font-medium text-slate-700">How DMS checks that it is installed</p>
                        <div class="grid gap-3 pkg-cols-2">
                            <label class="block text-sm text-slate-700"><span>Check</span>
                                <select name="detection_type" class="{{ $input }}" data-detect-type>
                                    <option value="file" @selected($detectionType === 'file')>A file exists</option>
                                    <option value="product_code" @selected($detectionType === 'product_code')>An MSI product is installed</option>
                                    <option value="version" @selected($detectionType === 'version')>A file has at least a version</option>
                                    <option value="registry" @selected($detectionType === 'registry')>A registry value is set</option>
                                </select>
                            </label>
                            <label class="block text-sm text-slate-700"><span>Value</span>
                                <input name="detection_value" value="{{ old('detection_value', $latestDetection['value'] ?? '') }}" required class="{{ $input }}{{ $err('detection_value') }}" translate="no" data-detect-value>
                                @error('detection_value')<span class="ds-error" role="alert">{{ $message }}</span>@enderror
                                <span class="ds-error" role="alert" data-error-for="detection_value" hidden></span>
                            </label>
                        </div>
                        <p class="text-xs text-slate-500" data-detection-help data-detect-help="file">How the PC checks that the app is installed: the full path of a file the app always has, for example <code translate="no">C:\Program Files\7-Zip\7z.exe</code>.</p>
                        <p class="text-xs text-slate-500" data-detect-help="product_code" hidden>The MSI product code, for example <code translate="no">{23170F69-40C1-2702-2409-000001000000}</code>. It is in Settings, Apps, or in the vendor's notes.</p>
                        <p class="text-xs text-slate-500" data-detect-help="version" hidden>File path, a vertical bar, then the lowest version that counts, for example <code translate="no">C:\Program Files\App\app.exe|2.1.0</code>.</p>
                        <p class="text-xs text-slate-500" data-detect-help="registry" hidden>Key path, value name and expected value, separated by vertical bars, for example <code translate="no">HKLM\SOFTWARE\Vendor\App|Version|2.1</code>.</p>
                    </div>
                </div>

                <details class="rounded-lg border border-slate-200" @if($errors->hasAny(['channel', 'install_args_json', 'uninstall_args_json'])) open @endif>
                    <summary class="px-3 py-2 text-sm text-slate-600"><span>Advanced: channel and extra settings as JSON</span></summary>
                    <div class="grid gap-3 border-t border-slate-200 p-3 pkg-cols-2">
                        <label class="block text-sm text-slate-700"><span>Channel</span>
                            <input name="channel" value="{{ old('channel') }}" placeholder="stable" class="{{ $input }}{{ $err('channel') }}" translate="no">
                        </label>
                        <span></span>
                        <label class="block text-sm text-slate-700"><span>Extra install settings (JSON)</span>
                            <textarea name="install_args_json" rows="3" placeholder='{{ $type === "archive_bundle" ? "e.g. {\"keep_artifact\":true}" : "e.g. {\"silent_args\":\"/S\"}" }}' class="{{ $input }} font-mono{{ $err('install_args_json') }}" translate="no">{{ old('install_args_json') }}</textarea>
                            <span class="ds-help">For settings the fields above do not cover. The fields above win when both set the same thing.</span>
                            @error('install_args_json')<span class="ds-error" role="alert">{{ $message }}</span>@enderror
                            <span class="ds-error" role="alert" data-error-for="install_args_json" hidden></span>
                        </label>
                        <label class="block text-sm text-slate-700"><span>Extra uninstall settings (JSON)</span>
                            <textarea name="uninstall_args_json" rows="3" placeholder='e.g. {"command":"C:\\Apps\\MyApp\\uninstall.exe /S"}' class="{{ $input }} font-mono{{ $err('uninstall_args_json') }}" translate="no">{{ old('uninstall_args_json') }}</textarea>
                            @error('uninstall_args_json')<span class="ds-error" role="alert">{{ $message }}</span>@enderror
                            <span class="ds-error" role="alert" data-error-for="uninstall_args_json" hidden></span>
                        </label>
                    </div>
                </details>

                <div class="grid gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-ui.button id="package-version-upload-submit" variant="primary" icon="save" type="submit">Save version</x-ui.button>
                        <x-ui.button variant="ghost" type="button" data-upload-cancel hidden>Cancel upload</x-ui.button>
                    </div>
                    <div class="h-2 w-full overflow-hidden rounded-full bg-slate-200" hidden data-upload-bar-wrap><div class="h-2 rounded-full bg-sky-600 transition-all" style="width:0%" data-upload-bar></div></div>
                    <p class="text-sm text-slate-600" role="status" aria-live="polite" data-upload-status></p>
                </div>
            </form>
        </x-ui.card>

        {{-- History: where each version went and how it did, in words. --}}
        <x-ui.card id="install-history" title="Install history" description="Every install and uninstall of this package, newest first." icon="history" :flush="true">
            @if ($deploymentJobs->isEmpty())
                <div class="p-4"><x-ui.empty title="Not installed anywhere yet" text="Open Install on PCs under a version to send it to a PC, a group or every PC." icon="download" /></div>
            @else
                <div class="max-h-[28rem] overflow-auto">
                    <table class="ds-table w-full text-sm">
                        <thead><tr><th scope="col">When</th><th scope="col">Where</th><th scope="col">What</th><th scope="col">Status</th><th scope="col">PCs</th><th scope="col"><span class="sr-only">Details</span></th></tr></thead>
                        <tbody>
                            @foreach($deploymentJobs as $job)
                                @php
                                    $summary = $runSummaryByJob[$job->id] ?? null;
                                    $versionOfJob = $versions->firstWhere('id', (string) (($job->payload ?? [])['package_version_id'] ?? ''));
                                @endphp
                                <tr>
                                    <td class="whitespace-nowrap">{{ $job->created_at?->isoFormat('YYYY-MM-DD HH:mm') }}</td>
                                    <td>
                                        @if ($job->target_type === 'group')
                                            <span class="text-slate-500">Group:</span> <a class="text-sky-700 underline" href="{{ route('admin.groups.show', ['groupId' => $job->target_id]) }}" translate="no">{{ $groupNames[$job->target_id] ?? $job->target_id }}</a>
                                        @else
                                            <span class="text-slate-500">PC:</span> <a class="text-sky-700 underline" href="{{ route('admin.devices.show', ['deviceId' => $job->target_id]) }}" translate="no">{{ $deviceNames[$job->target_id] ?? $job->target_id }}</a>
                                        @endif
                                    </td>
                                    <td><span>{{ \App\Support\Admin\JobTypeLabel::label($job->job_type) }}</span> @if ($versionOfJob)<span class="text-slate-500" translate="no">{{ \App\Support\Admin\PackageVersionLabel::format($versionOfJob->version) }}</span>@endif</td>
                                    <td><x-ui.badge :tone="$statusTone($job->status)">{{ \App\Support\Admin\JobTypeLabel::statusLabel($job->status) }}</x-ui.badge></td>
                                    <td class="whitespace-nowrap">
                                        @if ($summary)
                                            <span class="text-emerald-700"><span>Succeeded:</span> {{ $summary->success_runs }}</span>
                                            @if ($summary->failed_runs > 0) · <span class="text-red-700"><span>Failed:</span> {{ $summary->failed_runs }}</span>@endif
                                            @if ($summary->pending_runs > 0) · <span class="text-slate-600"><span>Waiting:</span> {{ $summary->pending_runs }}</span>@endif
                                        @else
                                            <span class="text-slate-500">No PC has picked it up yet.</span>
                                        @endif
                                    </td>
                                    <td><a class="text-sky-700 underline" href="{{ route('admin.jobs.show', $job->id) }}">Details</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.card>

        <section class="ds-card pkg-danger" style="border-color: var(--ds-danger-bd)">
            <div class="ds-card__header"><div class="min-w-0"><h2 class="ds-card__title"><x-icon name="trash-2" :size="16" /><span>Delete package</span></h2><p class="ds-card__desc">Removes the package with all its versions, files and install jobs. PCs that have it get an uninstall job.</p></div>
                <form method="POST" action="{{ route('admin.packages.delete', $package->id) }}" onsubmit="return confirm('Delete this package with all its versions, files and install jobs? PCs that have it get an uninstall job.');">
                    @csrf
                    @method('DELETE')
                    <x-ui.button variant="danger" icon="trash-2" type="submit">Delete package</x-ui.button>
                </form>
            </div>
        </section>
    </div>

    {{-- Messages of the scripts below, as page text so they are translated with the rest of the page. --}}
    <div hidden data-pkg-messages>
        <span data-msg="tooBig">This file is :size. This server accepts package files up to :max.</span>
        <span data-msg="progress">Uploading: :done of :total (:pct%)</span>
        <span data-msg="rate">:rate per second, about :min min left</span>
        <span data-msg="checking">Upload complete. DMS is checking and saving the file; a large file takes a minute...</span>
        <span data-msg="saved">Saved. Opening the version...</span>
        <span data-msg="fixErrors">Check the fields marked in red.</span>
        <span data-msg="network">The connection to the server was lost. Check the network, then press Save version again.</span>
        <span data-msg="tooLargeServer">The server's web server refused the file as too large. Ask the administrator to raise its upload limit, or use a download link instead.</span>
        <span data-msg="failed">Saving failed (:code). Reload the page and try again.</span>
        <span data-msg="canceled">Upload canceled.</span>
        <span data-msg="noFile">Choose the file, or switch to Download link.</span>
        <span data-msg="noLink">Paste the download link and its checksum, or switch to Upload a file.</span>
        <span data-msg="enterLink">Paste the download link first.</span>
        <span data-msg="hashing">Downloading the file to compute its checksum...</span>
        <span data-msg="hashed">Checksum filled in. Size: :size</span>
        <span data-msg="hashFailed">Could not get the checksum.</span>
        <span data-msg="confirmAll">Install this version on every PC that DMS manages?</span>
        <span data-msg="chooseTarget">Choose the PC or the group, or choose Every PC.</span>
        <span data-msg="placeholderDevice">Choose a PC...</span>
        <span data-msg="placeholderGroup">Choose a group...</span>
    </div>

    <script>
        (function () {
            var msgs = {};
            document.querySelectorAll('[data-pkg-messages] [data-msg]').forEach(function (el) { msgs[el.dataset.msg] = el.textContent.trim(); });
            function t(key, vars) {
                var text = msgs[key] || key;
                Object.keys(vars || {}).forEach(function (k) { text = text.split(':' + k).join(String(vars[k])); });
                return text;
            }
            function fmt(bytes) {
                var units = ['B', 'KB', 'MB', 'GB'], i = 0;
                while (bytes >= 1024 && i < units.length - 1) { bytes /= 1024; i++; }
                return (i ? bytes.toFixed(1) : bytes) + ' ' + units[i];
            }

            // ---- Add a version: file or link, drag and drop, progress bar, errors under the fields. ----
            var form = document.getElementById('package-version-upload-form');
            if (form) {
                var submit = document.getElementById('package-version-upload-submit');
                var cancel = form.querySelector('[data-upload-cancel]');
                var barWrap = form.querySelector('[data-upload-bar-wrap]');
                var bar = form.querySelector('[data-upload-bar]');
                var status = form.querySelector('[data-upload-status]');
                var formError = form.querySelector('[data-form-error]');
                var fileInput = form.querySelector('[data-file-input]');
                var fileName = form.querySelector('[data-file-name]');
                var drop = form.querySelector('[data-drop]');
                var maxBytes = Number(form.dataset.maxBytes || 0);
                var usesFile = form.dataset.usesFile === '1';
                var xhr = null;

                function source() { var r = form.querySelector('input[name="file_source"]:checked'); return r ? r.value : 'upload'; }
                function syncSource() {
                    form.querySelectorAll('[data-source]').forEach(function (el) { el.hidden = el.dataset.source !== source(); });
                }
                form.querySelectorAll('input[name="file_source"]').forEach(function (r) { r.addEventListener('change', syncSource); });
                syncSource();

                function showFile() {
                    var f = fileInput && fileInput.files[0];
                    if (fileName) { fileName.textContent = f ? f.name + ' (' + fmt(f.size) + ')' : ''; }
                    clearError('artifact');
                    if (f && maxBytes && f.size > maxBytes) { setError('artifact', t('tooBig', { size: fmt(f.size), max: fmt(maxBytes) })); }
                }
                if (fileInput) { fileInput.addEventListener('change', showFile); }
                if (drop && fileInput) {
                    ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
                    ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
                    drop.addEventListener('drop', function (e) {
                        if (e.dataTransfer && e.dataTransfer.files.length) { fileInput.files = e.dataTransfer.files; showFile(); }
                    });
                }

                form.querySelectorAll('[data-switch]').forEach(function (chip) {
                    chip.addEventListener('click', function () { var input = form.querySelector('[data-switches]'); if (input) { input.value = chip.dataset.switch; input.focus(); } });
                });

                var detectType = form.querySelector('[data-detect-type]');
                var detectValue = form.querySelector('[data-detect-value]');
                var examples = { file: 'C:\\Program Files\\7-Zip\\7z.exe', product_code: '{23170F69-40C1-2702-2409-000001000000}', version: 'C:\\Program Files\\App\\app.exe|2.1.0', registry: 'HKLM\\SOFTWARE\\Vendor\\App|Version|2.1' };
                function syncDetect() {
                    var v = detectType.value;
                    form.querySelectorAll('[data-detect-help]').forEach(function (p) { p.hidden = p.dataset.detectHelp !== v; });
                    if (detectValue) { detectValue.placeholder = examples[v] || ''; }
                }
                if (detectType) { detectType.addEventListener('change', syncDetect); syncDetect(); }

                function setError(field, message) {
                    var slot = form.querySelector('[data-error-for="' + field + '"]');
                    var input = form.querySelector('[name="' + field + '"]');
                    if (input) { input.classList.add('border-red-500'); input.setAttribute('aria-invalid', 'true'); }
                    if (slot) { slot.textContent = message; slot.hidden = false; return true; }
                    return false;
                }
                function clearError(field) {
                    var slot = form.querySelector('[data-error-for="' + field + '"]');
                    var input = form.querySelector('[name="' + field + '"]');
                    if (input) { input.classList.remove('border-red-500'); input.removeAttribute('aria-invalid'); }
                    if (slot) { slot.hidden = true; slot.textContent = ''; }
                }
                function clearAll() {
                    form.querySelectorAll('[data-error-for]').forEach(function (s) { clearError(s.dataset.errorFor); });
                    formError.classList.add('hidden'); formError.textContent = '';
                }
                function formMessage(text) { formError.textContent = text; formError.classList.remove('hidden'); formError.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
                function busy(on) {
                    submit.disabled = on; submit.classList.toggle('opacity-70', on);
                    cancel.hidden = !on;
                }

                form.addEventListener('submit', function (e) {
                    e.preventDefault();
                    clearAll();
                    var data = new FormData(form);
                    if (usesFile) {
                        if (source() === 'upload') {
                            data.delete('source_uri'); data.delete('sha256');
                            var f = fileInput.files[0];
                            if (!f) { setError('artifact', t('noFile')); formMessage(t('fixErrors')); return; }
                            if (maxBytes && f.size > maxBytes) { setError('artifact', t('tooBig', { size: fmt(f.size), max: fmt(maxBytes) })); formMessage(t('fixErrors')); return; }
                        } else {
                            data.delete('artifact');
                            if (!String(data.get('source_uri') || '').trim() || !String(data.get('sha256') || '').trim()) { formMessage(t('noLink')); return; }
                        }
                    }
                    data.delete('file_source');

                    xhr = new XMLHttpRequest();
                    var started = Date.now();
                    xhr.open('POST', form.action);
                    xhr.setRequestHeader('Accept', 'application/json');
                    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                    busy(true);
                    barWrap.hidden = false; bar.style.width = '0%';
                    xhr.upload.onprogress = function (ev) {
                        if (!ev.lengthComputable) { return; }
                        var pct = Math.floor(ev.loaded * 100 / ev.total);
                        bar.style.width = pct + '%';
                        var secs = (Date.now() - started) / 1000;
                        var rate = secs > 2 ? ev.loaded / secs : 0;
                        var text = t('progress', { done: fmt(ev.loaded), total: fmt(ev.total), pct: pct });
                        if (rate > 0 && ev.loaded < ev.total) { text += ', ' + t('rate', { rate: fmt(rate), min: Math.max(1, Math.round((ev.total - ev.loaded) / rate / 60)) }); }
                        status.textContent = text;
                    };
                    xhr.upload.onload = function () { bar.style.width = '100%'; status.textContent = t('checking'); };
                    xhr.onload = function () {
                        var body = {};
                        try { body = JSON.parse(xhr.responseText || '{}'); } catch (err) { body = {}; }
                        if (xhr.status >= 200 && xhr.status < 300 && body.redirect) {
                            status.textContent = t('saved');
                            var target = String(body.redirect).split('#');
                            if (target[0] === window.location.href.split('#')[0]) {
                                // Same page: only the anchor changes, which would not reload it.
                                window.location.hash = target[1] || '';
                                window.location.reload();
                            } else {
                                window.location.href = body.redirect;
                            }
                            return;
                        }
                        busy(false); barWrap.hidden = true; status.textContent = '';
                        if (xhr.status === 422 && body.errors) {
                            var shown = false;
                            Object.keys(body.errors).forEach(function (field) { shown = setError(field, body.errors[field][0]) || shown; });
                            formMessage(shown ? t('fixErrors') : (body.message || t('fixErrors')));
                            if (!shown && body.message) { formMessage(body.message); }
                            return;
                        }
                        if (xhr.status === 413) { formMessage(t('tooLargeServer')); return; }
                        formMessage(t('failed', { code: xhr.status }));
                    };
                    xhr.onerror = function () { busy(false); barWrap.hidden = true; status.textContent = ''; formMessage(t('network')); };
                    xhr.onabort = function () { busy(false); barWrap.hidden = true; status.textContent = t('canceled'); };
                    xhr.send(data);
                });
                cancel.addEventListener('click', function () { if (xhr) { xhr.abort(); } });

                var fetchBtn = document.getElementById('fetch-sha256-btn');
                var uriInput = document.getElementById('source-uri-input');
                var shaInput = document.getElementById('sha256-input');
                var fetchStatus = document.getElementById('fetch-sha256-status');
                if (fetchBtn && uriInput && shaInput && fetchStatus) {
                    fetchBtn.addEventListener('click', async function () {
                        var uri = (uriInput.value || '').trim();
                        if (!uri) { fetchStatus.textContent = t('enterLink'); fetchStatus.className = 'text-xs text-red-700'; return; }
                        fetchBtn.disabled = true;
                        fetchStatus.textContent = t('hashing'); fetchStatus.className = 'text-xs text-slate-500';
                        try {
                            var res = await fetch(@json(route('admin.packages.hash-from-uri')), {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()), 'Accept': 'application/json' },
                                body: JSON.stringify({ source_uri: uri })
                            });
                            var body = await res.json();
                            if (!res.ok) { throw new Error(body.error || t('hashFailed')); }
                            shaInput.value = body.sha256 || '';
                            fetchStatus.textContent = t('hashed', { size: fmt(Number(body.size_bytes || 0)) });
                            fetchStatus.className = 'text-xs text-emerald-700';
                        } catch (error) {
                            fetchStatus.textContent = error instanceof Error && error.message ? error.message : t('hashFailed');
                            fetchStatus.className = 'text-xs text-red-700';
                        } finally {
                            fetchBtn.disabled = false;
                        }
                    });
                }
            }

            // ---- Install on PCs: One PC / A group / Every PC, with a search over the names. ----
            document.querySelectorAll('[data-deploy-form]').forEach(function (deploy) {
                var select = deploy.querySelector('[data-target-select]');
                var search = deploy.querySelector('[data-target-search]');
                var pick = deploy.querySelector('[data-target-pick]');
                var allNote = deploy.querySelector('[data-all-note]');
                var options = Array.prototype.slice.call(select.options);
                var placeholder = options[0];
                function scope() { var r = deploy.querySelector('input[name="target_scope"]:checked'); return r ? r.value : 'device'; }
                function sync() {
                    var s = scope(), q = (search.value || '').trim().toLowerCase();
                    var all = s === 'all';
                    pick.hidden = all; allNote.hidden = !all;
                    select.disabled = all; select.required = !all;
                    placeholder.textContent = t(s === 'group' ? 'placeholderGroup' : 'placeholderDevice');
                    options.forEach(function (o) {
                        if (o === placeholder) { return; }
                        o.hidden = o.dataset.kind !== s || (q !== '' && o.textContent.toLowerCase().indexOf(q) === -1);
                    });
                    var chosen = select.selectedOptions[0];
                    if (all || (chosen && chosen.hidden)) { select.value = ''; }
                }
                deploy.querySelectorAll('input[name="target_scope"]').forEach(function (r) { r.addEventListener('change', sync); });
                search.addEventListener('input', sync);
                deploy.addEventListener('submit', function (e) {
                    if (scope() === 'all') {
                        if (!window.confirm(t('confirmAll'))) { e.preventDefault(); }
                        return;
                    }
                    if (!select.value) { e.preventDefault(); select.classList.add('border-red-500'); select.focus(); window.alert(t('chooseTarget')); }
                });
                sync();
            });
        })();
    </script>
</x-admin-layout>
