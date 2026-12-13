<x-admin-layout title="Temporary admin rights" heading="Directory">
    @php $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm'; $badge = ['requested' => 'bg-amber-100 text-amber-800', 'approved' => 'bg-sky-100 text-sky-800', 'active' => 'bg-green-100 text-green-800', 'rejected' => 'bg-slate-200 text-slate-700', 'expired' => 'bg-slate-200 text-slate-700', 'revoked' => 'bg-slate-200 text-slate-700', 'revoking' => 'bg-amber-100 text-amber-800', 'failed' => 'bg-red-100 text-red-800']; @endphp
    @include('admin.directory.partials.subnav', ['title' => 'Temporary administrator rights', 'description' => 'Temporary admin rights on a computer', 'help' => 'Give someone administrator rights on one computer for a limited time. You confirm with your own password, the computer removes the rights on time by itself, and everything is audited. On a computer protected by DMS Freeze, a restart also takes the rights away.'])

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 overflow-x-auto">
        <table class="w-full text-sm"><thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">Computer</th><th class="pr-3">Account</th><th class="pr-3">For</th><th class="pr-3">Why</th><th class="pr-3">Status</th><th class="pr-3">Ends</th><th></th></tr></thead><tbody>
        @forelse($grants as $g)
            <tr class="border-t border-slate-100 align-top" data-grant="{{ $g->id }}">
                <td class="py-2 pr-3">{{ $devices[$g->device_id]->hostname ?? $g->device_id }}</td><td class="pr-3">{{ $g->account }}</td><td class="pr-3">{{ $g->minutes }} min</td>
                <td class="pr-3 text-xs">{{ $g->reason }}@if($g->ticket)<span class="block text-slate-500">Ticket {{ $g->ticket }}</span>@endif
                    <span class="block text-slate-500">Asked by {{ $users[$g->requested_by]->name ?? '?' }}@if($g->decided_by), decided by {{ $users[$g->decided_by]->name ?? '?' }}@endif</span></td>
                <td class="pr-3"><span class="rounded-full px-2 py-0.5 text-xs {{ $badge[$g->status] ?? '' }}">{{ $g->status }}</span>@if($g->last_error)<span class="block text-xs text-red-700">{{ $g->last_error }}</span>@endif</td>
                <td class="pr-3 text-xs">{{ $g->expires_at?->format('Y-m-d H:i') ?? '-' }}</td>
                <td class="text-xs">
                    @if($g->status === 'requested' && $canApprove)
                        <form method="POST" action="{{ route('admin.directory.access.decide', $g->id) }}" class="flex flex-wrap items-end gap-1">@csrf<x-ui.confirm-password /><button name="decision" value="approve" class="rounded bg-skyline text-white px-2 py-1">Approve</button><button name="decision" value="reject" class="rounded bg-slate-100 px-2 py-1">Reject</button></form>
                    @endif
                    @if(in_array($g->status, ['requested', 'approved', 'active']) && $canRequest)
                        <form method="POST" action="{{ route('admin.directory.access.revoke', $g->id) }}" class="mt-1" onsubmit="return confirm('{{ $g->status === 'requested' ? 'Cancel this request for administrator rights?' : 'Revoke these administrator rights? The computer removes them the next time it checks in.' }}');">@csrf<button class="rounded bg-red-50 text-red-700 px-2 py-1">{{ ['active' => 'Revoke now', 'approved' => 'Revoke'][$g->status] ?? 'Cancel request' }}</button></form>
                    @endif
                </td>
            </tr>
        @empty<tr><td colspan="7" class="py-4 text-slate-600">No requests yet.</td></tr>@endforelse
        </tbody></table>
    </div>

    @if($canRequest)
        <form method="POST" action="{{ route('admin.directory.access.request') }}" class="rounded-2xl bg-white border border-slate-200 p-4 grid gap-3 md:grid-cols-3">
            @csrf
            <h3 class="font-semibold md:col-span-3">Give temporary administrator rights</h3>
            <div><label class="text-xs uppercase text-slate-500">Computer *</label><select name="device_id" required class="{{ $inputClass }} @error('device_id') is-invalid @enderror"><option value="">Choose...</option>@foreach($allDevices as $d)<option value="{{ $d->id }}" @selected(old('device_id') === $d->id)>{{ $d->hostname }}</option>@endforeach</select><x-ui.field-error name="device_id" /></div>
            <div><label class="text-xs uppercase text-slate-500">Person from the directory</label><select name="directory_user_id" class="{{ $inputClass }} @error('directory_user_id') is-invalid @enderror"><option value="">(type an account below)</option>@foreach($people as $p)<option value="{{ $p->id }}" @selected(old('directory_user_id') === $p->id)>{{ $p->username }}@if($p->display_name) - {{ $p->display_name }}@endif</option>@endforeach</select><x-ui.field-error name="directory_user_id" /></div>
            <div><label class="text-xs uppercase text-slate-500">...or account name</label><input name="account" value="{{ old('account') }}" maxlength="130" placeholder="alice or LAB\alice" class="{{ $inputClass }} @error('account') is-invalid @enderror"><x-ui.field-error name="account" /></div>
            <div><label class="text-xs uppercase text-slate-500">Minutes *</label><input type="number" name="minutes" min="5" max="1440" value="{{ old('minutes', 60) }}" required class="{{ $inputClass }} @error('minutes') is-invalid @enderror"><x-ui.field-error name="minutes" /></div>
            <div><label class="text-xs uppercase text-slate-500">Ticket (optional)</label><input name="ticket" value="{{ old('ticket') }}" maxlength="120" class="{{ $inputClass }} @error('ticket') is-invalid @enderror"><x-ui.field-error name="ticket" /></div>
            <div><label class="text-xs uppercase text-slate-500">Why *</label><input name="reason" value="{{ old('reason') }}" required maxlength="1000" class="{{ $inputClass }} @error('reason') is-invalid @enderror"><x-ui.field-error name="reason" /></div>
            <x-ui.confirm-password />
            <div class="md:col-span-3"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Give the rights</button></div>
        </form>
    @endif
</x-admin-layout>
