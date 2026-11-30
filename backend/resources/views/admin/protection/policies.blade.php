@php
    use App\Support\Protection\ProtectionFormat;

    $describe = function (array $s): string {
        $parts = ['provider '.(($s['provider'] ?? 'auto') === 'auto' ? 'auto' : \App\Support\Protection\ProtectionProviders::label($s['provider']))];
        $parts[] = ! empty($s['protected_volumes']) ? 'protects '.implode(', ', $s['protected_volumes']) : 'protects no volume';
        if (! empty($s['overlay_type'])) {
            $parts[] = $s['overlay_type'].' overlay'.(! empty($s['overlay_max_mb']) ? ' '.ProtectionFormat::megabytes($s['overlay_max_mb']) : '');
        }
        if (($s['provider'] ?? 'auto') === 'vhdx') {
            $parts[] = 'baseline + disposable child, no overlay or exclusions';
        } elseif (($s['provider'] ?? 'auto') === 'native') {
            $parts[] = 'shared overlay budget, no exclusions';
        } else {
            $parts[] = ($s['file_exclusions'] ?? 0).' file / '.($s['registry_exclusions'] ?? 0).' registry exclusions';
        }
        if (! empty($s['exclusion_presets'])) {
            $parts[] = 'presets '.implode(', ', $s['exclusion_presets']);
        }
        if (($s['persistent_spaces'] ?? 0) > 0) {
            $parts[] = $s['persistent_spaces'].' persistent space(s)';
        }
        if (! empty($s['initial_mode'])) {
            $parts[] = 'initial mode '.$s['initial_mode'];
        }
        if (($s['disable_fast_startup'] ?? null) !== null) {
            $parts[] = 'fast startup '.($s['disable_fast_startup'] ? 'disabled' : 'left as is');
        }

        return implode(' · ', $parts);
    };
@endphp
<x-protection.page title="Policies" description="Protection policies are ordinary policies whose version carries a workstation_protection rule. Create, version and assign them on the existing policy pages; push their configuration to devices from here.">
    <x-slot:actions>
        @if ($can['policies_read'])
            <a href="{{ route('admin.policies') }}" class="pr-btn pr-btn-primary">Open Policies</a>
            @if ($isSuperAdmin)<a href="{{ route('admin.catalog') }}" class="pr-btn pr-btn-secondary">Policy Catalog</a>@endif
        @endif
    </x-slot:actions>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 class="font-semibold text-slate-900">How a protection policy reaches a device</h3>
        <ol class="mt-3 grid gap-3 text-sm text-slate-700 md:grid-cols-3 xl:grid-cols-5">
            <li class="rounded-xl border border-slate-200 bg-slate-50 p-3"><span class="font-semibold">1. Create.</span> Use the catalog preset <span class="pr-mono text-xs">workstation_protection_baseline</span> ("Workstation Protection: Freeze C:") or add a <span class="pr-mono text-xs">workstation_protection</span> rule to a policy version. Exclusions that would let system changes persist are rejected.</li>
            <li class="rounded-xl border border-slate-200 bg-slate-50 p-3"><span class="font-semibold">2. Assign.</span> Assign the version to groups or devices on the Policies page; the existing policy system delivers it.</li>
            <li class="rounded-xl border border-slate-200 bg-slate-50 p-3"><span class="font-semibold">3. Push now (optional).</span> Send the same configuration straight away as a protection command, with a review step and a command history.</li>
        </ol>
        <p class="mt-3 text-xs text-slate-500">A policy carries configuration only. It never forces a freeze or thaw on a device whose engine is already initialised, so applying it again cannot undo an operator's thaw or a running maintenance session.</p>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-provider-guide>
        <h3 class="font-semibold text-slate-900">Which provider should a policy use?</h3>
        <p class="mt-2 rounded-lg border border-sky-200 bg-sky-50 p-3 text-sm text-sky-950" data-provider-product><span class="font-semibold">DMS Freeze supports several protection providers.</span> The certificate-free provider, DMS Native Protection (<span class="pr-mono">vhdx</span>), is the primary candidate: it needs no driver certificate and no Microsoft UWF, but it is <span class="font-semibold">experimental, not production-ready and pending validation</span>, and BitLocker is not available with it. DMS Kernel Protection (<span class="pr-mono">native</span>) is a research track that needs an attestation-signed driver for production (EV certificate and Microsoft Partner Center); today&#39;s driver is test-signed and for lab VMs only. Microsoft UWF is optional, for editions that include it.</p>
        <div class="mt-3 grid gap-3 text-sm text-slate-700 md:grid-cols-3">
            <div class="rounded-xl border border-slate-200 bg-slate-50 p-3"><p class="font-semibold">Auto <span class="pr-mono text-xs">"provider": "auto"</span></p><p class="mt-1 text-xs">The device picks. It prefers Windows UWF where the edition supports it, and uses the native driver where UWF is unavailable.</p></div>
            <div class="rounded-xl border border-slate-200 bg-slate-50 p-3"><p class="font-semibold">Microsoft UWF (optional) <span class="pr-mono text-xs">"provider": "uwf"</span></p><p class="mt-1 text-xs">Optional, kept for editions that include the Unified Write Filter (Enterprise, Education, IoT). Protects C: and other volumes, disk or RAM overlay, file and registry exclusions, persistent spaces.</p></div>
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-amber-950" data-provider-vhdx><p class="font-semibold">DMS Native Protection (experimental) <span class="pr-mono text-xs">"provider": "vhdx"</span></p>
                <ul class="mt-1 list-disc space-y-0.5 pl-4 text-xs">
                    <li>Certificate-free: Windows boots from a protected VHDX baseline and a disposable differencing child; every restart returns C: to the baseline. Uses only Microsoft-signed boot components.</li>
                    <li>Rule fields: <span class="pr-mono">volumes</span> (C: only), <span class="pr-mono">baseline.keep_versions</span> (1-5), <span class="pr-mono">host_space</span> (warning and critical free MB), <span class="pr-mono">persistent_folders</span> (folders kept outside the protected disk). No overlay, exclusions or persistent spaces.</li>
                    <li class="font-semibold">BitLocker is not available with this provider. Experimental: not production-ready.</li>
                </ul>
            </div>
            <div class="rounded-xl border border-slate-200 bg-slate-50 p-3" data-provider-recovery><p class="font-semibold">DMS Recovery (experimental) <span class="pr-mono text-xs">"provider": "recovery"</span></p><p class="mt-1 text-xs">Offline revert through the device recovery environment. Planned for later: it is listed so the model is complete, but a policy cannot select it yet.</p></div>
            <div class="rounded-xl border border-sky-200 bg-sky-50 p-3 text-sky-950"><p class="font-semibold">DMS Kernel Protection (research) <span class="pr-mono text-xs">"provider": "native"</span></p>
                <ul class="mt-1 list-disc space-y-0.5 pl-4 text-xs">
                    <li>Secondary volumes (D:, E:, ...), and the system volume C: when the device's driver reports the <span class="pr-mono">system_volume</span> capability and the system is ready (the engine prepares C: and asks for a restart).</li>
                    <li>RAM overlay, or a disk overlay when the driver reports <span class="pr-mono">disk_overlay</span> (4096 MiB default for C:); one budget (<span class="pr-mono">overlay.max_size_mb</span>) split evenly across the protected volumes, 16 MiB to 16 GiB each.</li>
                    <li>Persistent spaces (up to 8 per volume, 64 MiB to 1 TiB; created or deleted only while the host volume is thawed). No file or registry exclusions, no commit, no servicing mode: a policy that asks for them is refused.</li>
                    <li>Takes effect at the next restart. Test-signed: it loads only on devices with Windows test signing on (lab use). Works on every edition, including Pro and Home.</li>
                </ul>
            </div>
        </div>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <form method="GET" action="{{ route('admin.protection.policies') }}" class="flex flex-wrap items-end gap-3">
            <div class="min-w-[14rem] flex-1">
                <label for="p-search" class="pr-label">Search protection policies</label>
                <input id="p-search" type="text" name="search" value="{{ $search }}" maxlength="100" placeholder="policy name" class="pr-field">
            </div>
            <button type="submit" class="pr-btn pr-btn-primary">Search</button>
            @if ($search !== '')<a href="{{ route('admin.protection.policies') }}" class="pr-btn pr-btn-secondary">Clear</a>@endif
        </form>
    </section>

    <section class="space-y-4">
        @forelse ($policies as $policy)
            <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-policy-row="{{ $policy['id'] }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h3 class="text-lg font-semibold text-slate-900">
                            @if ($can['policies_read'])<a href="{{ route('admin.policies.show', ['policyId' => $policy['id']]) }}" class="hover:underline">{{ $policy['name'] }}</a>@else{{ $policy['name'] }}@endif
                        </h3>
                        <p class="text-xs text-slate-500"><span class="pr-mono">{{ $policy['slug'] }}</span> · {{ $policy['category'] }}</p>
                    </div>
                    <x-protection.badge :tone="$policy['status'] === 'active' ? 'emerald' : 'slate'">{{ $policy['status'] }}</x-protection.badge>
                </div>

                <div class="mt-4 space-y-3">
                    @foreach ($policy['versions'] as $version)
                        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3" data-policy-version="{{ $version['id'] }}">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="text-sm font-semibold text-slate-900">Version {{ $version['version_number'] }} <x-protection.badge :tone="$version['status'] === 'active' ? 'emerald' : 'slate'">{{ $version['status'] }}</x-protection.badge>@unless ($version['enforce']) <x-protection.badge tone="amber">not enforced</x-protection.badge>@endunless</p>
                                    <p class="mt-1 text-xs text-slate-600">{{ $describe($version['summary']) }}</p>
                                    <p class="mt-1 text-xs text-slate-500">Published {{ ProtectionFormat::dateTime($version['published_at']) }}</p>
                                </div>
                                <div class="text-right text-xs text-slate-600">
                                    <p>{{ number_format($version['assigned_device_count']) }} {{ \Illuminate\Support\Str::plural('device', $version['assigned_device_count']) }} assigned</p>
                                    <p>{{ number_format($version['applied_device_count']) }} reported it applied</p>
                                </div>
                            </div>
                            <p class="mt-2 flex flex-wrap gap-1 text-xs">
                                @forelse ($version['assignments'] as $assignment)
                                    <x-protection.badge tone="sky" wrap>{{ $assignment['target_type'] }}: {{ $assignment['target_name'] ?? 'unknown' }}</x-protection.badge>
                                @empty
                                    <span class="text-slate-500">Not assigned to anything yet.</span>
                                @endforelse
                            </p>
                            @if ($can['manage'])
                                <details class="mt-3 rounded-lg border border-slate-200 bg-white p-3">
                                    <summary class="pr-summary text-xs font-semibold text-slate-700">Push this configuration now</summary>
                                    <form method="POST" action="{{ route('admin.protection.actions.start') }}" class="mt-3 space-y-3">
                                        @csrf
                                        <input type="hidden" name="op" value="configure_policy">
                                        <input type="hidden" name="policy_version_id" value="{{ $version['id'] }}">
                                        <input type="hidden" name="return_to" value="{{ url()->full() }}">
                                        @include('admin.protection.partials.target-picker', ['pickerId' => 'pv-'.$version['id'], 'groups' => $groups])
                                        <button type="submit" class="pr-btn pr-btn-caution">Review push</button>
                                    </form>
                                </details>
                            @endif
                        </div>
                    @endforeach
                </div>
            </article>
        @empty
            <x-protection.empty title="{{ $search !== '' ? 'No protection policy matches that search' : 'No protection policy exists yet' }}">
                A policy shows up here when one of its versions has a workstation_protection rule. Create one from the catalog preset on the Policies pages.
            </x-protection.empty>
        @endforelse
    </section>
    <div>{{ $policies->links('admin.protection.partials.pagination') }}</div>

    @if ($can['manage'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="font-semibold text-slate-900">Check a configuration</h3>
            <p class="mt-1 text-sm text-slate-600">Paste a workstation_protection configuration (JSON) to validate it, including the exclusion deny-list, without saving anything.</p>
            <form method="POST" action="{{ route('admin.protection.policies.validate') }}" class="mt-3 space-y-3">
                @csrf
                <div class="max-w-xs">
                    <label for="p-starter" class="pr-label">Start from a template</label>
                    <select id="p-starter" class="pr-field" data-starter>
                        <option value="">Choose a provider...</option>
                        <option value="native_system">DMS Kernel Protection (research): freeze C: + D: with disk overlay and a persistent space</option>
                        <option value="auto">Auto: freeze C:</option>
                        <option value="uwf">Microsoft UWF (optional): freeze C:</option>
                        <option value="native">DMS Kernel Protection (research): freeze D: (RAM overlay)</option>
                        <option value="vhdx">DMS Native Protection: freeze C:</option>
                    </select>
                </div>
                <p class="max-w-xl rounded-lg border border-amber-300 bg-amber-50 p-2 text-xs text-amber-950" data-vhdx-policy-notice role="note">DMS Native Protection (<span class="pr-mono">vhdx</span>) is experimental and not production-ready. BitLocker is not available with this provider.</p>
                <textarea id="p-config" name="config" rows="9" class="pr-field pr-mono text-xs" placeholder='{"provider": "auto", "volumes": [{"volume": "C:", "protect": true}]}' required>{{ old('config') }}</textarea>
                @error('config')<p class="pr-error">{{ $message }}</p>@enderror
                <button type="submit" class="pr-btn pr-btn-secondary">Validate</button>
            </form>
            @if (is_array($validation))
                <div class="mt-4 rounded-xl border p-3 text-sm {{ $validation['valid'] ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-rose-200 bg-rose-50 text-rose-900' }}" data-validation-result="{{ $validation['valid'] ? 'valid' : 'invalid' }}">
                    @if ($validation['valid'])
                        <p class="font-semibold">The configuration is valid.</p>
                        <p class="mt-1 text-xs">Normalised copy (trimmed, upper-case drive letters, de-duplicated exclusions):</p>
                        <pre class="pr-code mt-2">{{ $validation['normalized'] }}</pre>
                    @else
                        <p class="font-semibold">The configuration is not valid.</p>
                        <ul class="mt-2 list-disc space-y-1 pl-5 text-xs">
                            @foreach ($validation['errors'] as $error)
                                <li><span class="pr-mono">{{ $error['path'] }}</span> <x-protection.badge tone="rose" class="pr-mono">{{ $error['code'] }}</x-protection.badge> {{ $error['message'] }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif
        </section>
        <script>
            (function () {
                var select = document.querySelector('[data-starter]');
                var box = document.getElementById('p-config');
                if (!select || !box) { return; }
                var templates = {
                    auto: { provider: 'auto', volumes: [{ volume: 'C:', protect: true }], overlay: { type: 'disk', max_size_mb: 4096 }, initial_mode: 'frozen' },
                    uwf: { provider: 'uwf', volumes: [{ volume: 'C:', protect: true }], overlay: { type: 'disk', max_size_mb: 4096 }, exclusion_presets: ['dms_agent_state', 'domain_trust'], initial_mode: 'frozen' },
                    native: { provider: 'native', volumes: [{ volume: 'D:', protect: true }], overlay: { type: 'ram', max_size_mb: 1024 }, initial_mode: 'frozen' },
                    vhdx: { provider: 'vhdx', volumes: [{ volume: 'C:', protect: true }], baseline: { keep_versions: 2 }, host_space: { warning_free_mb: 20480, critical_free_mb: 10240 }, persistent_folders: [{ path: 'C:\\Users\\Public\\Persistent', label: 'Persistent' }], initial_mode: 'frozen' },
                    native_system: { provider: 'native', volumes: [{ volume: 'C:', protect: true }, { volume: 'D:', protect: true }], overlay: { type: 'disk', max_size_mb: 8192 }, persistent_spaces: [{ label: 'Data', size_mb: 10240, drive_letter: 'P:', hidden: false }], initial_mode: 'frozen' }
                };
                select.addEventListener('change', function () {
                    if (templates[select.value]) { box.value = JSON.stringify(templates[select.value], null, 2); }
                });
            })();
        </script>
    @endif
</x-protection.page>
