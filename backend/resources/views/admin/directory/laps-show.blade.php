<x-admin-layout title="Local admin password" heading="Directory">
    @php $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm'; @endphp
    @include('admin.directory.partials.subnav', ['title' => ($device->hostname ?? 'Computer').' / '.$account->account_name, 'description' => 'Local admin password status', 'help' => 'Status '.$account->status.'. Changed '.($account->rotated_at?->diffForHumans() ?? 'not yet').'. Generation '.$account->generation.'.'])

    @if($revealed !== null)
        <div class="rounded-2xl border border-amber-300 bg-amber-50 p-4 mb-4" data-revealed>
            <h3 class="font-semibold">Password for {{ $account->account_name }}</h3>
            <p class="mt-2"><code class="select-all rounded bg-white border border-amber-200 px-3 py-2 text-lg font-mono break-all">{{ $revealed }}</code></p>
            <p class="text-xs text-amber-900 mt-2">Shown once; this page is not stored. DMS changes the password again{{ $account->reveal_rotation_due_at ? ' at about '.$account->reveal_rotation_due_at->format('H:i') : '' }}, so write it down only if you need it now. This reveal is recorded in the audit log.</p>
        </div>
    @endif

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4">
        <h3 class="font-semibold mb-2">Show the password</h3>
        @if(! $canReveal)
            <p class="text-sm text-slate-600">You do not have permission to show local administrator passwords.</p>
        @elseif(! $account->sealed)
            <p class="text-sm text-slate-600">No password is stored yet. The computer sets one the next time it checks in.</p>
        @else
                <form method="POST" action="{{ route('admin.directory.laps.reveal', $account->id) }}" class="grid gap-2 md:grid-cols-3">@csrf
                    <input name="reason" required maxlength="1000" placeholder="Why do you need it? (recorded)" value="{{ old('reason') }}" class="{{ $inputClass }}">
                    <x-ui.confirm-password />
                    <button class="rounded bg-skyline text-white px-4 py-2 text-sm">Show password</button>
                    <p class="text-xs text-slate-600 md:col-span-3">The password is changed again shortly after you have seen it.</p></form>
        @endif
    </div>

    @if($canManage)
        <form method="POST" action="{{ route('admin.directory.laps.rotate', $account->id) }}" class="rounded-2xl bg-white border border-slate-200 p-4 flex items-center justify-between gap-3">@csrf
            <p class="text-sm text-slate-600">Set a new random password now (applied the next time the computer checks in).</p><button class="rounded bg-slate-100 text-slate-800 px-3 py-2 text-xs">Change password now</button></form>
    @endif
    <p class="text-xs text-slate-500 mt-3"><a class="underline" href="{{ route('admin.directory.laps.index') }}">Back to the list</a></p>
</x-admin-layout>
