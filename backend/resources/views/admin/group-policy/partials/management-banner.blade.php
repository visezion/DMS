@if (! $capability->available)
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
