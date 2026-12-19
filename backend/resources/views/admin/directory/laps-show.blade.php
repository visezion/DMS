<x-admin-layout title="Local admin password" heading="Directory">
    @include('admin.directory.partials.subnav', ['title' => ($device->hostname ?? 'Computer').' / '.$account->account_name, 'description' => 'Local admin password status', 'help' => 'Status '.$account->status.'. Changed '.($account->rotated_at?->diffForHumans() ?? 'not yet').'. Generation '.$account->generation.'.'])
    @include('partials.modern-desk.directory-kit')
    @include('partials.modern-desk.directory-laps-show')

    <div class="space-y-6" data-dir-classic>
        @if($revealed !== null)
            <div class="rounded-2xl border border-amber-300 bg-amber-50 p-4" data-revealed>
                <h3 class="font-semibold">Password for {{ $account->account_name }}</h3>
                <p class="mt-2"><code class="select-all rounded bg-white border border-amber-200 px-3 py-2 text-lg font-mono break-all">{{ $revealed }}</code></p>
                <p class="text-xs text-amber-900 mt-2">Shown once; this page is not stored. DMS changes the password again{{ $account->reveal_rotation_due_at ? ' at about '.$account->reveal_rotation_due_at->format('H:i') : '' }}, so write it down only if you need it now. This reveal is recorded in the audit log.</p>
            </div>
        @endif

        <x-ui.card title="Show the password" icon="eye">
            @if(! $canReveal)
                <x-ui.empty icon="lock" title="You do not have permission to show local administrator passwords." />
            @elseif(! $account->sealed)
                <x-ui.empty icon="clock" title="No password is stored yet. The computer sets one the next time it checks in." />
            @else
                <form method="POST" action="{{ route('admin.directory.laps.reveal', $account->id) }}" class="grid gap-2 md:grid-cols-3">@csrf
                    <input name="reason" required maxlength="1000" placeholder="Why do you need it? (recorded)" value="{{ old('reason') }}" class="ds-input">
                    <x-ui.confirm-password />
                    <x-ui.button type="submit" variant="primary" icon="eye">Show password</x-ui.button>
                    <p class="text-xs text-slate-600 md:col-span-3">The password is changed again shortly after you have seen it.</p></form>
            @endif
        </x-ui.card>

        @if($canManage)
            <x-ui.card title="Change the password" icon="refresh-cw">
                <form method="POST" action="{{ route('admin.directory.laps.rotate', $account->id) }}" class="flex flex-wrap items-center justify-between gap-3">@csrf
                    <p class="text-sm text-slate-600">Set a new random password now (applied the next time the computer checks in).</p><x-ui.button type="submit">Change password now</x-ui.button></form>
            </x-ui.card>
        @endif
        <p class="text-xs text-slate-500"><a class="underline" href="{{ route('admin.directory.laps.index') }}">Back to the list</a></p>
    </div>
</x-admin-layout>
