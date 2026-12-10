@php use App\Support\Protection\ProtectionFormat; @endphp
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <h3 class="font-semibold text-slate-900">Configuration to push</h3>
    @if ($policyVersion)
        <input type="hidden" name="policy_version_id" value="{{ $v['policy_version_id'] }}">
        @php $s = $policyVersion['summary']; @endphp
        <p class="mt-2 text-sm font-medium text-slate-800">{{ $policyVersion['label'] }}</p>
        <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2 xl:grid-cols-4">
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Provider</dt><dd class="font-medium">{{ $s['provider'] }}</dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Volumes</dt><dd class="font-medium">{{ ! empty($s['protected_volumes']) ? implode(', ', $s['protected_volumes']) : 'none protected' }}</dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Overlay</dt><dd class="font-medium">{{ $s['overlay_type'] ?? 'default' }}@if ($s['overlay_max_mb']) {{ ProtectionFormat::megabytes($s['overlay_max_mb']) }}@endif</dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Exclusions</dt><dd class="font-medium">{{ $s['file_exclusions'] }} file, {{ $s['registry_exclusions'] }} registry</dd></div>
        </dl>
        <p class="pr-hint">Configuration only. It never changes the current freeze or thaw mode of a device that already has one.</p>
    @else
        <p class="mt-2 rounded-lg border border-rose-300 bg-rose-50 p-2 text-sm text-rose-900">That policy version has no workstation protection rule, so there is nothing to push. Go back and pick a protection policy version.</p>
    @endif
    @error('policy_version_id')<p class="pr-error">{{ $message }}</p>@enderror
</section>
