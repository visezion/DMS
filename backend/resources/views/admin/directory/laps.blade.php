<x-admin-layout title="Local admin passwords" heading="Directory">
    @php $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm'; $badge = ['ok' => 'bg-green-100 text-green-800', 'pending' => 'bg-amber-100 text-amber-800', 'rotating' => 'bg-amber-100 text-amber-800', 'failed' => 'bg-red-100 text-red-800']; @endphp
    @include('admin.directory.partials.subnav', ['title' => 'Local administrator passwords', 'description' => 'Unique local admin passwords', 'help' => 'DMS sets a different random password for a local administrator account on each computer, keeps it encrypted, and changes it again after use. Windows LAPS cannot do this without Active Directory or Entra, so DMS does it itself.'])

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 overflow-x-auto">
        <table class="w-full text-sm"><thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">Computer</th><th class="pr-3">Account</th><th class="pr-3">Status</th><th class="pr-3">Changed</th><th class="pr-3">Next change</th><th></th></tr></thead><tbody>
        @forelse($accounts as $a)
            <tr class="border-t border-slate-100">
                <td class="py-2 pr-3">{{ $devices[$a->device_id]->hostname ?? $a->device_id }}</td><td class="pr-3">{{ $a->account_name }}</td>
                <td class="pr-3"><span class="rounded-full px-2 py-0.5 text-xs {{ $badge[$a->status] ?? 'bg-slate-100' }}">{{ $a->status }}</span>@if($a->last_error)<span class="block text-xs text-red-700">{{ $a->last_error }}</span>@endif</td>
                <td class="pr-3 text-xs">{{ $a->rotated_at?->diffForHumans() ?? 'not yet' }}</td><td class="pr-3 text-xs">{{ $a->next_rotation_at?->diffForHumans() ?? '-' }}</td>
                <td><a class="text-skyline underline text-xs" href="{{ route('admin.directory.laps.show', $a->id) }}">Open</a></td>
            </tr>
        @empty<tr><td colspan="6" class="py-4 text-slate-600">No account is managed yet.</td></tr>@endforelse
        </tbody></table>
        <div class="mt-3">{{ $accounts->links() }}</div>
    </div>

    @if($pending->isNotEmpty() && $canApprove)
        <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4">
            <h3 class="font-semibold mb-2">Waiting for your decision</h3>
            @foreach($pending as $p)
                <form method="POST" action="{{ route('admin.directory.laps.decide', $p->id) }}" class="border-b border-slate-100 py-2 text-sm flex flex-wrap items-center gap-2">@csrf
                    <span class="flex-1">{{ $p->reason }}</span>
                    <input name="note" placeholder="Note (optional)" class="rounded border border-slate-300 px-2 py-1 text-xs">
                    <x-ui.confirm-password />
                    <button name="decision" value="approve" class="rounded bg-skyline text-white px-3 py-1 text-xs">Approve</button>
                    <button name="decision" value="reject" class="rounded bg-slate-100 px-3 py-1 text-xs">Reject</button></form>
            @endforeach
        </div>
    @endif

    @if($canManage)
        <form method="POST" action="{{ route('admin.directory.laps.enroll') }}" class="rounded-2xl bg-white border border-slate-200 p-4 grid gap-3 md:grid-cols-4">
            @csrf
            <h3 class="font-semibold md:col-span-4">Manage a local administrator account</h3>
            <div><label class="text-xs uppercase text-slate-500">Computer *</label><select name="device_id" required class="{{ $inputClass }} @error('device_id') is-invalid @enderror"><option value="">Choose...</option>@foreach($allDevices as $d)<option value="{{ $d->id }}" @selected(old('device_id') === $d->id)>{{ $d->hostname }}</option>@endforeach</select><x-ui.field-error name="device_id" /></div>
            <div><label class="text-xs uppercase text-slate-500">Account name *</label><input name="account_name" value="{{ old('account_name') }}" required maxlength="64" placeholder="dmsadmin" class="{{ $inputClass }} @error('account_name') is-invalid @enderror"><x-ui.field-error name="account_name" /></div>
            <div><label class="text-xs uppercase text-slate-500">Change every (hours)</label><input type="number" name="interval_hours" value="{{ old('interval_hours') }}" min="1" max="8760" placeholder="720" class="{{ $inputClass }} @error('interval_hours') is-invalid @enderror"><x-ui.field-error name="interval_hours" /></div>
            <div class="flex items-end"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Start managing</button></div>
            <p class="text-xs text-slate-600 md:col-span-4">Use a dedicated account that DMS owns. The account must already exist on the computer, or be created by your imaging process; DMS only changes its password. The built-in Administrator account is not special-cased here: name it explicitly if you want it managed.</p>
        </form>
    @endif
</x-admin-layout>
