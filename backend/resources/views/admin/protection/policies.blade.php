@php
    use App\Support\Protection\ProtectionFormat;

    $describe = function (array $s): string {
        $parts = ['provider '.($s['provider'] ?? 'auto')];
        $parts[] = ! empty($s['protected_volumes']) ? 'protects '.implode(', ', $s['protected_volumes']) : 'protects no volume';
        if (! empty($s['overlay_type'])) {
            $parts[] = $s['overlay_type'].' overlay'.(! empty($s['overlay_max_mb']) ? ' '.ProtectionFormat::megabytes($s['overlay_max_mb']) : '');
        }
        $parts[] = ($s['file_exclusions'] ?? 0).' file / '.($s['registry_exclusions'] ?? 0).' registry exclusions';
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
        <ol class="mt-3 grid gap-3 text-sm text-slate-700 md:grid-cols-3">
            <li class="rounded-xl border border-slate-200 bg-slate-50 p-3"><span class="font-semibold">1. Create.</span> Use the catalog preset <span class="pr-mono text-xs">workstation_protection_baseline</span> ("Workstation Protection: Freeze C:") or add a <span class="pr-mono text-xs">workstation_protection</span> rule to a policy version. Exclusions that would let system changes persist are rejected.</li>
            <li class="rounded-xl border border-slate-200 bg-slate-50 p-3"><span class="font-semibold">2. Assign.</span> Assign the version to groups or devices on the Policies page; the existing policy system delivers it.</li>
            <li class="rounded-xl border border-slate-200 bg-slate-50 p-3"><span class="font-semibold">3. Push now (optional).</span> Send the same configuration straight away as a protection command, with a review step and a command history.</li>
        </ol>
        <p class="mt-3 text-xs text-slate-500">A policy carries configuration only. It never forces a freeze or thaw on a device whose engine is already initialised, so applying it again cannot undo an operator's thaw or a running maintenance session.</p>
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
                <textarea name="config" rows="9" class="pr-field pr-mono text-xs" placeholder='{"provider": "auto", "volumes": [{"volume": "C:", "protect": true}]}' required>{{ old('config') }}</textarea>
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
    @endif
</x-protection.page>
