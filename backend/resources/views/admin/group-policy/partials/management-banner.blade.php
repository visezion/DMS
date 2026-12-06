@php
    $gpoAvailability = app(\App\Services\GroupPolicy\GroupPolicyAvailability::class);
    $gpoUnlockLeft = $gpoAvailability->perSessionUnlock() ? app(\App\Services\GroupPolicy\GpoSessionUnlock::class)->minutesLeft((string) $gpoAvailability->instance()?->id) : 0;
@endphp
@if (! $capability->available && $capability->reason === \App\Services\GroupPolicy\GpoCapability::LOCKED)
    <x-ui.alert tone="info" data-gpo-locked>
        <p><strong>Viewing only.</strong> {{ $capability->message }}</p>
        @if ($canManage)
            <form method="POST" action="{{ route('admin.gpo.unlock') }}" class="mt-2 flex flex-wrap items-end gap-2" data-gpo-unlock>
                @csrf
                <x-ui.field label="Administrator password"><input class="ds-input" type="password" name="admin_password" required maxlength="512" autocomplete="off"></x-ui.field>
                <x-ui.button type="submit" size="sm" variant="primary" icon="key-round">Unlock changes</x-ui.button>
            </form>
            <p class="mt-1 text-xs">DMS checks the password with the domain controller and keeps it encrypted in your session only. It is never stored, logged or shown.</p>
        @endif
    </x-ui.alert>
@elseif ($capability->available && $gpoUnlockLeft > 0 && $canManage)
    <div class="flex flex-wrap items-center gap-2 text-xs text-slate-600" data-gpo-unlocked="{{ $gpoUnlockLeft }}">
        <span>Group Policy changes are unlocked in this session for</span> <strong>{{ $gpoUnlockLeft }}</strong> <span>more minutes.</span>
        <form method="POST" action="{{ route('admin.gpo.lock') }}">@csrf<x-ui.button type="submit" size="sm" icon="lock">Lock now</x-ui.button></form>
    </div>
@elseif (! $capability->available)
    @php $fixable = in_array($capability->reason, [\App\Services\GroupPolicy\GpoCapability::CREDENTIALS_MISSING, \App\Services\GroupPolicy\GpoCapability::SSH_INCOMPLETE, \App\Services\GroupPolicy\GpoCapability::SSH_FAILED, \App\Services\GroupPolicy\GpoCapability::CONFIG_INVALID, \App\Services\GroupPolicy\GpoCapability::SAMBA_TOOL_MISSING, \App\Services\GroupPolicy\GpoCapability::WINDOWS_SERVER], true); @endphp
    <x-ui.alert tone="info" data-gpo-management-off="{{ $capability->reason }}">
        <p><strong>Viewing only.</strong> {{ $capability->message }}</p>
        @if ($capability->reason === \App\Services\GroupPolicy\GpoCapability::WINDOWS_SERVER)<p class="mt-1 text-sm">To make changes from this server, set "Where samba-tool runs" to <strong>ssh</strong> in the Samba AD connection and give a Linux host with the Samba tools (a domain controller works).</p>@endif
        @if ($canManage && $fixable)
            <div class="mt-2 flex flex-wrap gap-2">
                <x-ui.button size="sm" variant="primary" :href="route('admin.gpo.setup')" icon="network">Domain connection</x-ui.button>
                @if ($integrationUrl)<x-ui.button size="sm" :href="$integrationUrl" icon="settings">Open the Samba AD connection</x-ui.button>@endif
                <form method="POST" action="{{ route('admin.gpo.capability') }}">@csrf<x-ui.button type="submit" size="sm" icon="refresh-cw">Check again</x-ui.button></form>
            </div>
        @endif
    </x-ui.alert>
@elseif ($canManage && request()->routeIs('admin.gpo.index'))
    <p class="text-xs text-slate-500" data-gpo-management-on="{{ app(\App\Services\GroupPolicy\GroupPolicyAvailability::class)->channel() }}"><span>Changes go to the domain controller through samba-tool</span> (<span>{{ app(\App\Services\GroupPolicy\GroupPolicyAvailability::class)->channel() === 'ssh' ? 'over SSH' : 'on this server' }}</span>@if ($v = app(\App\Services\GroupPolicy\GroupPolicyAvailability::class)->toolVersion()), <code>{{ $v }}</code>@endif).</p>
@endif
