<x-admin-layout title="Sources and sign-in" heading="Directory">
    @php $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm'; $btn = 'rounded px-3 py-1 text-xs'; @endphp
    @include('admin.directory.partials.subnav', ['title' => 'Sources and sign-in', 'description' => 'Optional directory and SSO', 'help' => 'Optional. DMS works without any of this. A directory server fills the Directory automatically; single sign-on lets administrators sign in with your identity provider. Local sign-in with a password and MFA always remains for break-glass accounts.'])

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4">
        <h3 class="font-semibold mb-2">Connected sources</h3>
        @forelse($instances as $i)
            <div class="border border-slate-200 rounded-xl p-3 mb-3" data-source="{{ $i->id }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="font-medium">{{ $i->name }} <span class="text-xs text-slate-500">({{ $i->connector === 'ldap' ? 'directory server: read-only sync' : 'single sign-on (OpenID Connect)' }})</span></div>
                        <div class="text-xs mt-1"><span class="rounded-full px-2 py-0.5 bg-slate-100 text-slate-700">{{ $i->state }}</span>
                            @if($i->last_checked_at) checked {{ $i->last_checked_at->diffForHumans() }}@endif</div>
                        @if($i->last_error)<div class="text-xs text-red-700 mt-1">Last error: {{ $i->last_error }}</div>@endif
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <a href="{{ route('admin.integrations.edit', $i->id) }}" class="{{ $btn }} bg-slate-100 text-slate-800">Configure</a>
                        @if($i->connector === 'ldap' && $canManage)
                            <form method="POST" action="{{ route('admin.directory.sources.sync', $i->id) }}">@csrf<input type="hidden" name="mode" value="preview"><button class="{{ $btn }} bg-slate-100 text-slate-800">Preview</button></form>
                            <form method="POST" action="{{ route('admin.directory.sources.sync', $i->id) }}">@csrf<input type="hidden" name="mode" value="run"><button class="{{ $btn }} bg-skyline text-white">Sync now</button></form>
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
            <p class="text-sm text-slate-600">No directory server or single sign-on configured.</p>
        @endforelse
        <a href="{{ route('admin.integrations.index') }}" class="inline-block rounded bg-slate-100 text-slate-700 px-3 py-2 text-xs">Add or change in Settings &gt; Integrations</a>
    </div>

    <form method="POST" action="{{ route('admin.directory.sources.policy') }}" class="rounded-2xl bg-white border border-slate-200 p-4 grid gap-3 md:grid-cols-2">
        @csrf
        <h3 class="font-semibold md:col-span-2">Sign-in and privileged access policy</h3>
        <label class="text-sm flex items-start gap-2"><input type="checkbox" name="reveal_requires_approval" value="1" @checked($policy['reveal_requires_approval']) class="mt-1"> A second person must approve before a local administrator password is shown</label>
        <label class="text-sm flex items-start gap-2"><input type="checkbox" name="four_eyes" value="1" @checked($policy['four_eyes']) @disabled(!$isPlatformAdmin) class="mt-1"> Temporary admin rights need a different person to approve (platform administrator setting)</label>
        <label class="text-sm flex items-start gap-2 md:col-span-2"><input type="checkbox" name="local_login" value="1" @checked($policy['local_login']) @disabled(!$isPlatformAdmin) class="mt-1"> Allow local password sign-in for everyone. When off, only platform administrators with MFA can still sign in locally (break-glass); everyone else uses single sign-on.</label>
        <div><label class="text-xs uppercase text-slate-500">Longest temporary admin period (minutes)</label><input type="number" name="max_minutes" min="5" max="1440" value="{{ $policy['max_minutes'] }}" class="{{ $inputClass }}"></div>
        <div><label class="text-xs uppercase text-slate-500">Change the password this many minutes after it was shown</label><input type="number" name="rotate_after_reveal_minutes" min="1" max="1440" value="{{ $policy['rotate_after_reveal_minutes'] }}" class="{{ $inputClass }}"></div>
        <div class="md:col-span-2"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Save policy</button></div>
    </form>
</x-admin-layout>
