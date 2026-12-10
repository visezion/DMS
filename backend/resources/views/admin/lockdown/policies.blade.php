@php use App\Services\Lockdown\LockdownText; @endphp
<x-lockdown.page title="Policies" description="Application and USB rules" help="Application control and USB rules. Start with the audit policy: it blocks nothing.">
    @include('admin.lockdown.partials.approvals', ['approvals' => $approvals, 'can' => $can, 'userId' => $userId])

    @if ($can['audit'] || $can['device_control'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-create-policy>
            <h3 class="text-lg font-semibold text-slate-900">Create a policy</h3>
            <p class="mt-1 text-sm text-slate-600">Pick what to do and where. A PC can have one application control policy. Enforce is not on this list: you reach it from an audit policy, confirmed with your password.</p>
            <form method="post" action="{{ route('admin.lockdown.policies.store') }}" class="mt-4 grid gap-3 md:grid-cols-3">
                @csrf
                <label class="text-sm text-slate-700">What
                    <select name="preset" class="pr-field mt-1 w-full">
                        @foreach ($presets as $preset)
                            @if (($preset['rule_type'] === 'app_control' && $can['audit']) || ($preset['rule_type'] === 'device_control' && $can['device_control']))
                                <option value="{{ $preset['key'] }}">{{ $preset['label'] }}</option>
                            @endif
                        @endforeach
                    </select>
                </label>
                <label class="text-sm text-slate-700 md:col-span-2">Applies to
                    <select name="target" class="pr-field mt-1 w-full" data-target>
                        <optgroup label="Rooms and groups">@foreach ($groups as $group)<option value="group:{{ $group->id }}">{{ $group->name }}</option>@endforeach</optgroup>
                        <optgroup label="One PC">@foreach ($devices as $device)<option value="device:{{ $device->id }}">{{ $device->hostname }}</option>@endforeach</optgroup>
                    </select>
                </label>
                <div class="md:col-span-3"><button type="submit" class="pr-btn pr-btn-primary">Create and send to the PCs</button></div>
            </form>
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-app-control-policies>
        <h3 class="text-lg font-semibold text-slate-900">Application control policies</h3>
        @forelse ($cards as $card)
            <a href="{{ route('admin.lockdown.policies.show', ['policyId' => $card['policy']->id]) }}" class="mt-3 block rounded-xl border border-slate-200 p-3 hover:shadow-md" data-policy-link="{{ $card['policy']->id }}">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-medium text-slate-900 break-words" translate="no">{{ $card['policy']->name }}</span>
                    <x-protection.badge :tone="LockdownText::MODE_TONES[$card['mode']]">{{ LockdownText::mode($card['mode']) }}</x-protection.badge>
                </div>
                <p class="mt-1 text-xs text-slate-500">Revision {{ $card['revision'] }}, {{ $card['allow_hash_count'] + $card['allow_path_count'] }} allowed {{ \Illuminate\Support\Str::plural('app', $card['allow_hash_count'] + $card['allow_path_count']) }}, {{ $card['gate']['ready_count'] }} of {{ $card['gate']['total'] }} PCs ready</p>
            </a>
        @empty
            <x-protection.empty class="mt-4" title="No application control policy yet">Create "App Control — audit (recommended start)" above.</x-protection.empty>
        @endforelse
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-device-control-policies>
        <h3 class="text-lg font-semibold text-slate-900">USB and device rules</h3>
        @forelse ($usbPolicies as $policy)
            <div class="mt-3 rounded-xl border border-slate-200 p-3"><span class="font-medium text-slate-900 break-words" translate="no">{{ $policy->name }}</span></div>
        @empty
            <x-protection.empty class="mt-4" title="No USB rule yet">Create "Block USB storage" or "Read-only USB storage" above.</x-protection.empty>
        @endforelse
    </section>

    @include('admin.lockdown.partials.notes')
</x-lockdown.page>
