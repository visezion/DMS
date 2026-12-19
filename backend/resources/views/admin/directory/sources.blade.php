<x-admin-layout title="Sources and sign-in" heading="Directory">
    @php
        $stateTone = fn ($s) => match (true) { in_array($s, ['enabled', 'active'], true) => 'success', $s === 'degraded' => 'warning', in_array($s, ['error', 'failed'], true) => 'danger', default => 'neutral' };
    @endphp
    @include('admin.directory.partials.subnav', ['title' => 'Sources and sign-in', 'description' => 'Optional directory and SSO', 'help' => 'Optional. DMS works without any of this. A directory server fills the Directory automatically; single sign-on lets administrators sign in with your identity provider. Local sign-in with a password and MFA always remains for break-glass accounts.'])

    @include('partials.modern-desk.directory-kit')
    @include('partials.modern-desk.directory-sources')

    <div class="space-y-6" data-dir-classic>
        <x-ui.card title="Connected sources" icon="plug">
            <x-slot:actions><x-ui.button size="sm" icon="settings" :href="route('admin.integrations.index')">Add or change in Settings &gt; Integrations</x-ui.button></x-slot:actions>
            @forelse($instances as $i)
                <div class="rounded-xl border p-3 mb-3" style="border-color: var(--ds-border)" data-source="{{ $i->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <div class="font-medium">{{ $i->name }} <span class="text-xs text-slate-500">({{ $i->connector === 'ldap' ? 'directory server: read-only sync' : 'single sign-on (OpenID Connect)' }})</span></div>
                            <div class="text-xs mt-1 flex flex-wrap items-center gap-2"><x-ui.badge :tone="$stateTone($i->state)" :label="\App\Models\ConnectorInstance::stateLabel($i->state)" />
                                @if($i->last_checked_at)<span>checked {{ $i->last_checked_at->diffForHumans() }}</span>@endif</div>
                            @if($i->last_error)<div class="text-xs text-red-700 mt-1">Last error: {{ $i->last_error }}</div>@endif
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <x-ui.button size="sm" icon="settings" :href="route('admin.integrations.edit', $i->id)">Configure</x-ui.button>
                            @if($i->connector === 'ldap' && $canManage)
                                <form method="POST" action="{{ route('admin.directory.sources.sync', $i->id) }}">@csrf<input type="hidden" name="mode" value="preview"><x-ui.button type="submit" size="sm" icon="eye">Preview</x-ui.button></form>
                                <form method="POST" action="{{ route('admin.directory.sources.sync', $i->id) }}">@csrf<input type="hidden" name="mode" value="run"><x-ui.button type="submit" size="sm" variant="primary" icon="refresh-cw">Sync now</x-ui.button></form>
                            @endif
                        </div>
                    </div>
                    @if($i->connector === 'ldap')
                        @php $rep = $last[$i->id] ?? null; $pre = $preview[$i->id] ?? null; @endphp
                        @if($rep)
                            <p class="text-xs text-slate-600 mt-2">Last sync {{ \Illuminate\Support\Carbon::parse($rep['finished_at'])->diffForHumans() }}:
                                @if($rep['aborted'])<span class="text-red-700">stopped - {{ $rep['aborted'] }}</span>
                                @else people +{{ $rep['users']['create'] }} / changed {{ $rep['users']['update'] }} / disabled {{ $rep['users']['disable'] + $rep['users']['deprovision'] }}; groups +{{ $rep['groups']['create'] }}; computers +{{ $rep['computers']['create'] }}.@endif</p>
                        @endif
                        @if($pre)
                            <details class="mt-2" @if(! $rep || $pre['finished_at'] > ($rep['finished_at'] ?? '')) open @endif><summary class="text-xs cursor-pointer text-slate-700">What a sync would change (preview from {{ \Illuminate\Support\Carbon::parse($pre['finished_at'])->diffForHumans() }}, nothing was changed)</summary>
                                @if($pre['aborted'])<p class="text-xs text-red-700 mt-1">{{ $pre['aborted'] }}</p>
                                @else<ul class="mt-1 text-xs list-disc pl-5 max-h-64 overflow-auto">@forelse($pre['changes'] as $line)<li>{{ $line }}</li>@empty<li>No changes.</li>@endforelse</ul>@endif</details>
                        @endif
                    @else
                        <p class="text-xs text-slate-600 mt-2">Register this redirect address at your identity provider: <code class="bg-slate-100 px-1" data-sso-callback>{{ $callbackUrl }}</code></p>
                    @endif
                </div>
            @empty
                <x-ui.empty icon="plug" title="No directory server or single sign-on configured." text="DMS works fully without them. Connect one in Settings to fill the directory automatically.">
                    <x-ui.button size="sm" variant="primary" :href="route('admin.integrations.index')">Add or change in Settings &gt; Integrations</x-ui.button>
                </x-ui.empty>
            @endforelse
        </x-ui.card>

        <x-ui.card title="Sign-in and privileged access policy" icon="shield-check">
            <form method="POST" action="{{ route('admin.directory.sources.policy') }}" class="grid gap-3 md:grid-cols-2">
                @csrf
                <label class="text-sm flex items-start gap-2 md:col-span-2"><input type="checkbox" name="local_login" value="1" @checked($policy['local_login']) @disabled(!$isPlatformAdmin) class="mt-1"> Allow local password sign-in for everyone. When off, only platform administrators with MFA can still sign in locally (break-glass); everyone else uses single sign-on.</label>
                <div><label class="ds-label">Longest temporary admin period (minutes)</label><input type="number" name="max_minutes" min="5" max="1440" value="{{ old('max_minutes', $policy['max_minutes']) }}" class="ds-input @error('max_minutes') is-invalid @enderror"><x-ui.field-error name="max_minutes" /></div>
                <div><label class="ds-label">Change the password this many minutes after it was shown</label><input type="number" name="rotate_after_reveal_minutes" min="1" max="1440" value="{{ old('rotate_after_reveal_minutes', $policy['rotate_after_reveal_minutes']) }}" class="ds-input @error('rotate_after_reveal_minutes') is-invalid @enderror"><x-ui.field-error name="rotate_after_reveal_minutes" /></div>
                <div class="md:col-span-2"><x-ui.button type="submit" variant="primary" icon="check">Save policy</x-ui.button></div>
            </form>
        </x-ui.card>
    </div>
</x-admin-layout>
