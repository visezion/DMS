@php use App\Services\Lockdown\LockdownText; @endphp
<x-lockdown.page title="Policies" description="Application and USB rules" help="Application control and USB rules. Start with the audit policy: it blocks nothing.">
    @include('partials.modern-desk.lockdown-policies')
    <div class="space-y-5" data-gl-classic>
    @php
        $enforcing = collect($cards)->where('mode', 'enforce')->count();
        $auditing = collect($cards)->where('mode', 'audit')->count();
    @endphp
    <section class="ds-stats" aria-label="Counts">
        <x-ui.stat label="Learning (audit)" icon="eye" :value="number_format($auditing)" hint="Nothing is blocked yet" />
        <x-ui.stat label="Enforcing" icon="shield-check" :value="number_format($enforcing)" hint="Unapproved programs are blocked" />
        <x-ui.stat label="USB and device rules" icon="usb" :value="number_format(count($usbPolicies))" />
    </section>

    @include('admin.lockdown.partials.approvals', ['approvals' => $approvals, 'can' => $can, 'userId' => $userId])

    @if ($can['audit'] || $can['device_control'])
        <x-ui.card title="Create a policy" description="Pick what to do and where. A PC can have one application control policy. Enforce is not on this list: you reach it from an audit policy, confirmed with your password." icon="plus" data-create-policy>
            <form method="post" action="{{ route('admin.lockdown.policies.store') }}" class="grid gap-3 md:grid-cols-3">
                @csrf
                <label class="text-sm" style="color: var(--ds-text-2)">What
                    <select name="preset" class="pr-field mt-1 w-full">
                        @foreach ($presets as $preset)
                            @if (($preset['rule_type'] === 'app_control' && $can['audit']) || ($preset['rule_type'] === 'device_control' && $can['device_control']))
                                <option value="{{ $preset['key'] }}">{{ $preset['label'] }}</option>
                            @endif
                        @endforeach
                    </select>
                </label>
                <label class="text-sm md:col-span-2" style="color: var(--ds-text-2)">Applies to
                    <select name="target" class="pr-field mt-1 w-full" data-target>
                        <optgroup label="Rooms and groups">@foreach ($groups as $group)<option value="group:{{ $group->id }}">{{ $group->name }}</option>@endforeach</optgroup>
                        <optgroup label="One PC">@foreach ($devices as $device)<option value="device:{{ $device->id }}">{{ $device->hostname }}</option>@endforeach</optgroup>
                    </select>
                </label>
                <div class="md:col-span-3"><button type="submit" class="ds-btn ds-btn--primary"><x-icon name="rocket" :size="16" /><span>Create and send to the PCs</span></button></div>
            </form>
        </x-ui.card>
    @endif

    <x-ui.card title="Application control policies" icon="app-window" data-app-control-policies>
        @forelse ($cards as $card)
            <a href="{{ route('admin.lockdown.policies.show', ['policyId' => $card['policy']->id]) }}" class="@if (! $loop->first) mt-3 @endif block rounded-xl border p-3 transition hover:shadow-md" style="border-color: var(--ds-border)" data-policy-link="{{ $card['policy']->id }}">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-medium break-words" translate="no">{{ $card['policy']->name }}</span>
                    <x-lockdown.mode-badge :mode="$card['mode']" />
                </div>
                <p class="mt-1 text-xs" style="color: var(--ds-muted)">Revision {{ $card['revision'] }}, {{ $card['allow_hash_count'] + $card['allow_path_count'] }} allowed {{ \Illuminate\Support\Str::plural('app', $card['allow_hash_count'] + $card['allow_path_count']) }}, {{ $card['gate']['ready_count'] }} of {{ $card['gate']['total'] }} PCs ready</p>
            </a>
        @empty
            <x-ui.empty icon="app-window" title="No application control policy yet">Create "App Control — audit (recommended start)" above.</x-ui.empty>
        @endforelse
    </x-ui.card>

    <x-ui.card title="USB and device rules" icon="usb" data-device-control-policies>
        @forelse ($usbPolicies as $policy)
            <div class="@if (! $loop->first) mt-3 @endif rounded-xl border p-3" style="border-color: var(--ds-border)"><span class="font-medium break-words" translate="no">{{ $policy->name }}</span></div>
        @empty
            <x-ui.empty icon="usb" title="No USB rule yet">Create "Block USB storage" or "Read-only USB storage" above.</x-ui.empty>
        @endforelse
    </x-ui.card>

    @include('admin.lockdown.partials.notes')
    </div>
</x-lockdown.page>
