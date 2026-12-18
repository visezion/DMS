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
<x-protection.page title="Policies" description="Rules for protecting PCs" help="Rules for how PCs are protected, kept as ordinary policies. Create, version and assign them on the policy pages, then push the settings to PCs from here.">
    <x-slot:actions>
        @if ($can['policies_read'])
            <a href="{{ route('admin.policies') }}" class="pr-btn pr-btn-primary">Open Policies</a>
            @if ($isSuperAdmin)<a href="{{ route('admin.catalog') }}" class="pr-btn pr-btn-secondary">Policy Catalog</a>@endif
        @endif
    </x-slot:actions>

    @php
        $muVersions = collect($policies->items())->flatMap(fn ($p) => $p['versions']);
        $muAssigned = (int) $muVersions->sum('assigned_device_count');
        $muApplied = (int) $muVersions->sum('applied_device_count');
        $muIdle = $muVersions->filter(fn ($v) => empty($v['assignments']))->count();
    @endphp
    @include('partials.modern-desk.protection-admin-strip', ['stats' => [
        ['label' => 'Protection policies', 'value' => number_format($policies->total())],
        ['label' => 'Versions', 'value' => number_format($muVersions->count()), 'hint' => 'On this page'],
        ['label' => 'Devices assigned', 'value' => number_format($muAssigned), 'hint' => 'On this page'],
        ['label' => 'Reported it applied', 'value' => number_format($muApplied), 'tone' => $muAssigned > $muApplied ? 'warn' : ($muAssigned > 0 ? 'ok' : null), 'hint' => 'On this page'],
        ['label' => 'Not assigned yet', 'value' => number_format($muIdle), 'tone' => $muIdle > 0 ? 'warn' : 'ok', 'hint' => 'Versions on this page'],
    ]])
    <section data-mu-guide class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <x-ui.section title="How a protection policy reaches a device" icon="list-checks" />
        <ol class="mt-3 grid gap-3 text-sm text-slate-700 md:grid-cols-3 xl:grid-cols-5">
            <li class="rounded-xl border border-slate-200 bg-slate-50 p-3"><span class="font-semibold">1. Create.</span> Use the catalog preset <span class="font-medium">DMS Native Protection: freeze C:</span> <span class="text-[11px] text-slate-400" translate="no">workstation_protection_vhdx</span>, or <span class="font-medium">Microsoft UWF: Freeze C:</span> <span class="text-[11px] text-slate-400" translate="no">workstation_protection_baseline</span> on editions that include UWF, or add a protection rule <span class="text-[11px] text-slate-400" translate="no">workstation_protection</span> to a policy version. Exclusions that would let system changes persist are rejected.</li>
            <li class="rounded-xl border border-slate-200 bg-slate-50 p-3"><span class="font-semibold">2. Assign.</span> Assign the version to groups or devices on the Policies page; the existing policy system delivers it.</li>
            <li class="rounded-xl border border-slate-200 bg-slate-50 p-3"><span class="font-semibold">3. Push now (optional).</span> Send the same configuration straight away as a protection command, with a review step and a command history.</li>
        </ol>
        <p class="mt-3 text-xs text-slate-500">A policy carries configuration only. It never forces a freeze or thaw on a device whose engine is already initialized, so applying it again cannot undo an operator's thaw or a running maintenance session.</p>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-provider-guide data-mu-guide>
        <x-ui.section title="Which provider should a policy use?" icon="shield-check" />
        <p class="mt-2 rounded-lg border border-sky-200 bg-sky-50 p-3 text-sm text-sky-950" data-provider-product><span class="font-semibold">Choose one of two providers.</span> On Windows Pro (most lab and office PCs) use DMS Native Protection <span class="text-[11px] text-slate-400" translate="no">vhdx</span>: it needs no driver certificate and no Microsoft UWF, but it is <span class="font-semibold">experimental, not production-ready and pending validation</span>, and BitLocker is not available with it. Microsoft UWF <span class="text-[11px] text-slate-400" translate="no">uwf</span> is the choice for Enterprise, Education and IoT editions, which include it.</p>
        <div class="mt-3 grid gap-3 text-sm text-slate-700 md:grid-cols-2">
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-amber-950" data-provider-vhdx><p class="font-semibold">DMS Native Protection (experimental) <span class="text-[11px] text-slate-400" translate="no">"provider": "vhdx"</span></p>
                <ul class="mt-1 list-disc space-y-0.5 pl-4 text-xs">
                    <li>Certificate-free: Windows boots from a protected VHDX baseline and a disposable differencing child; every restart returns C: to the baseline. Uses only Microsoft-signed boot components. Works on Pro.</li>
                    <li>Settings you can give it: the volume (C: only), how many baseline versions to keep (1-5) <span class="text-[11px] text-slate-400" translate="no">baseline.keep_versions</span>, the free-space warning and critical levels in MB <span class="text-[11px] text-slate-400" translate="no">host_space</span>, and folders kept outside the protected disk <span class="text-[11px] text-slate-400" translate="no">persistent_folders</span>. No overlay, exclusions or persistent spaces.</li>
                    <li class="font-semibold">BitLocker is not available with this provider. Experimental: not production-ready. Try it on a test PC first.</li>
                </ul>
            </div>
            <div class="rounded-xl border border-slate-200 bg-slate-50 p-3" data-provider-uwf><p class="font-semibold">Microsoft UWF (optional) <span class="text-[11px] text-slate-400" translate="no">"provider": "uwf"</span></p><p class="mt-1 text-xs">For editions that include the Unified Write Filter (Enterprise, Education, IoT); not available on Pro. Protects C: and other volumes, disk or RAM overlay, file and registry exclusions, persistent spaces.</p></div>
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
                A policy shows up here when one of its versions has a protection rule. Create one from the catalog preset on the Policies pages.
            </x-protection.empty>
        @endforelse
    </section>
    <div>{{ $policies->links('admin.protection.partials.pagination') }}</div>

    @if ($can['manage'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <x-ui.section title="Check a configuration" icon="circle-check" />
            <p class="mt-1 text-sm text-slate-600">Paste a protection configuration (JSON) to validate it, including the exclusion deny-list, without saving anything.</p>
            <form method="POST" action="{{ route('admin.protection.policies.validate') }}" class="mt-3 space-y-3">
                @csrf
                <div class="max-w-xs">
                    <label for="p-starter" class="pr-label">Start from a template</label>
                    <select id="p-starter" class="pr-field" data-starter>
                        <option value="">Choose a provider...</option>
                        <option value="vhdx">DMS Native Protection: freeze C:</option>
                        <option value="uwf">Microsoft UWF (optional): freeze C:</option>
                    </select>
                </div>
                <p class="hidden max-w-xl rounded-lg border border-amber-300 bg-amber-50 p-2 text-xs text-amber-950" data-vhdx-policy-notice role="note">DMS Native Protection <span class="text-[11px] text-slate-400" translate="no">vhdx</span> is experimental and not production-ready. BitLocker is not available with this provider.</p>
                <textarea id="p-config" translate="no" name="config" rows="9" class="pr-field pr-mono text-xs" placeholder='{"provider": "vhdx", "volumes": [{"volume": "C:", "protect": true}]}' required>{{ old('config') }}</textarea>
                @error('config')<p class="pr-error">{{ $message }}</p>@enderror
                <button type="submit" class="pr-btn pr-btn-secondary">Validate</button>
            </form>
            @if (is_array($validation))
                <div class="mt-4 rounded-xl border p-3 text-sm {{ $validation['valid'] ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-rose-200 bg-rose-50 text-rose-900' }}" data-validation-result="{{ $validation['valid'] ? 'valid' : 'invalid' }}">
                    @if ($validation['valid'])
                        <p class="font-semibold">The configuration is valid.</p>
                        <p class="mt-1 text-xs">Normalized copy (trimmed, upper-case drive letters, de-duplicated exclusions):</p>
                        <pre class="pr-code mt-2">{{ $validation['normalized'] }}</pre>
                    @else
                        <p class="font-semibold">The configuration is not valid.</p>
                        <ul class="mt-2 list-disc space-y-1 pl-5 text-xs">
                            @foreach ($validation['errors'] as $error)
                                <li title="{{ $error['code'] }}">@if (($error['path'] ?? '') !== 'config')<span class="pr-mono" translate="no">{{ $error['path'] }}</span>: @endif{{ $error['message'] }}</li>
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
                    uwf: { provider: 'uwf', volumes: [{ volume: 'C:', protect: true }], overlay: { type: 'disk', max_size_mb: 4096 }, exclusion_presets: ['dms_agent_state', 'domain_trust'], initial_mode: 'frozen' },
                    vhdx: { provider: 'vhdx', volumes: [{ volume: 'C:', protect: true }], baseline: { keep_versions: 2 }, host_space: { warning_free_mb: 20480, critical_free_mb: 10240 }, persistent_folders: [{ path: 'C:\\Users\\Public\\Persistent', label: 'Persistent' }], initial_mode: 'frozen' }
                };
                // The experimental-provider notice is only shown once the text (or the template) names that provider.
                var notice = document.querySelector('[data-vhdx-policy-notice]');
                function showNotice() {
                    if (notice) { notice.classList.toggle('hidden', !/"provider"\s*:\s*"vhdx"/.test(box.value)); }
                }
                select.addEventListener('change', function () {
                    if (templates[select.value]) { box.value = JSON.stringify(templates[select.value], null, 2); }
                    showNotice();
                });
                box.addEventListener('input', showNotice);
                showNotice();
            })();
        </script>
    @endif
</x-protection.page>
