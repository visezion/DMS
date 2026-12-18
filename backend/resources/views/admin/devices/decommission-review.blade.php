<x-admin-layout title="Remove from DMS and the domain" heading="Devices">
    @php
        $input = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm';
        $blocked = $plan['blockers'] !== [];
        $p = $plan['protection'];
    @endphp
    <x-ui.page-header title="Remove from DMS and the domain" description="Take a PC out of management" icon="monitor" eyebrow="Devices">
        <a href="{{ route('admin.devices.show', $device->id) }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-700 hover:border-slate-400">Back to the device</a>
    </x-ui.page-header>
    {{-- Modern view only: the checklist (hero, blockers, timeline). The classic header, name block, blockers and plan below are hidden there. --}}
    @include('partials.modern-desk.device-decommission', ['dcMode' => 'review'])
    <div class="mb-4" data-dc-classic>
        <p class="text-lg font-semibold text-slate-800" translate="no">{{ $device->hostname }}</p>
        <p class="text-sm text-slate-600">This takes the PC out of management and out of the domain, step by step. Nothing is sent before you confirm below.</p>
    </div>

    @if ($blocked)
        <section class="mb-4 rounded-2xl border border-red-300 bg-red-50 p-4 text-sm text-red-900" data-decommission-blockers data-dc-classic>
            <p class="font-semibold">This PC cannot be removed yet</p>
            <ul class="mt-2 list-disc space-y-1 pl-5">
                @foreach ($plan['blockers'] as $blocker)
                    <li>{{ $blocker }}</li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="mb-4 rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-800" data-decommission-plan data-dc-classic>
        <h3 class="font-semibold text-slate-900">What happens, in this order</h3>
        <p class="mt-1 text-xs text-slate-500">Each step waits until the PC confirms it. If a step fails, the run stops there and you can retry it, skip it or cancel.</p>
        <ol class="mt-3 list-decimal space-y-2 pl-5">
            <li><span class="font-medium">Remove DMS protection.</span>
                @if ($p['native'])<span>DMS Native Protection is removed first: the PC restarts into its original Windows, and everything stored only inside the protected disk since the last baseline is lost.</span>@endif
                @if ($p['engine'])<span>The protection engine is removed.</span>@endif
                @if (! $p['native'] && ! $p['engine'])<span>No DMS protection is installed.</span>@endif
            </li>
            <li><span class="font-medium">Remove temporary administrator rights.</span> <span>{{ $plan['grants'] > 0 ? 'Still active: '.$plan['grants'] : 'None are active.' }}</span></li>
            <li><span class="font-medium">Uninstall the apps DMS installed.</span>
                @if ($plan['packages'] !== [])
                    <span class="block text-xs text-slate-600" translate="no">{{ implode(', ', array_slice($plan['packages'], 0, 10)) }}{{ count($plan['packages']) > 10 ? ' (+'.(count($plan['packages']) - 10).')' : '' }}</span>
                @else
                    <span>None.</span>
                @endif
                <span>The PC also leaves its DMS groups.</span>
            </li>
            <li><span class="font-medium">Remove DMS settings.</span>
                <span>Policies: {{ $plan['policies'] }}</span>
                @if ($plan['app_control'])<span class="block">Application control</span>@endif
                @if ($plan['windows_update'])<span class="block">The Windows Update policy</span>@endif
                @if ($plan['sign_in'])<span class="block">The Windows sign-in package</span>@endif
            </li>
            <li><span class="font-medium">Set a new local administrator password.</span>
                @if ($plan['laps'])
                    <span>It stays viewable on the server after the removal, so you can always sign in to the PC.</span>
                    <span class="block text-xs"><span>Account:</span> <span class="font-mono" translate="no">{{ $plan['laps']->account_name }}</span></span>
                @else
                    No managed local administrator account.
                @endif
            </li>
            <li><span class="font-medium">Leave the domain.</span> The PC joins the workgroup WORKGROUP. Domain accounts can no longer sign in to it; use the local administrator.</li>
            <li><span class="font-medium">Remove the DMS agent.</span> Also its watchdog task and its device certificate. The PC restarts a minute later.</li>
            <li><span class="font-medium">Clean up on the server.</span>
                @if ($plan['ad']['connected'])
                    <span>The computer account is deleted from Active Directory (Samba).</span>
                @else
                    <span>{{ $plan['ad']['message'] }}</span>
                @endif
                <span>The device certificate is revoked and the device is marked "Removed from DMS".</span>
            </li>
        </ol>
        <h3 class="mt-4 font-semibold text-slate-900">What stays</h3>
        <ul class="mt-1 list-disc space-y-1 pl-5 text-slate-700">
            <li>Windows, every user file and profile, and the apps DMS did not install.</li>
            <li>The device record in DMS, with its history and the local administrator password.</li>
        </ul>
    </section>

    @if (! $blocked)
        <form method="POST" action="{{ route('admin.devices.decommission.start', $device->id) }}" class="dc-form rounded-2xl border border-red-300 bg-white p-4 text-sm" data-decommission-form>
            @csrf
            @error('decommission')<p class="mb-3 rounded border border-red-300 bg-red-50 px-3 py-2 text-red-800">{{ $message }}</p>@enderror
            <div class="grid gap-3 md:grid-cols-2">
                <div class="md:col-span-2">
                    <label for="dc-reason" class="text-xs uppercase text-slate-500">Reason (required)</label>
                    <textarea id="dc-reason" name="reason" rows="2" minlength="5" maxlength="500" required class="{{ $input }}">{{ old('reason') }}</textarea>
                    @error('reason')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="dc-hostname" class="text-xs uppercase text-slate-500">Type the PC name to confirm: <span class="font-mono normal-case" translate="no">{{ $device->hostname }}</span></label>
                    <input id="dc-hostname" name="confirm_hostname" required autocomplete="off" class="{{ $input }}" value="{{ old('confirm_hostname') }}">
                    @error('confirm_hostname')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
                <div><x-ui.confirm-password /></div>
            </div>
            <div class="mt-4 flex flex-wrap items-center gap-3">
                <button type="submit" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700" data-decommission-start>Remove from DMS and the domain</button>
                <a href="{{ route('admin.devices.show', $device->id) }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm text-slate-700">Cancel, change nothing</a>
            </div>
        </form>
    @endif
</x-admin-layout>
