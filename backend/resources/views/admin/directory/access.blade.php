<x-admin-layout title="Temporary admin rights" heading="Directory">
    @php $tones = ['requested' => 'warning', 'approved' => 'info', 'active' => 'success', 'rejected' => 'neutral', 'expired' => 'neutral', 'revoked' => 'neutral', 'revoking' => 'warning', 'failed' => 'danger']; @endphp
    @include('admin.directory.partials.subnav', ['title' => 'Temporary administrator rights', 'description' => 'Temporary admin rights on a computer', 'help' => 'Give someone administrator rights on one computer for a limited time. You confirm with your own password, the computer removes the rights on time by itself, and everything is audited. On a computer protected by DMS Freeze, a restart also takes the rights away.'])
    @include('partials.modern-desk.directory-kit')
    @include('partials.modern-desk.directory-access')

    <div class="space-y-6" data-dir-classic>
        <x-ui.card title="Requests and rights" icon="clock" flush>
            @if($grants->count() === 0)
                <x-ui.empty icon="clock" title="No requests yet." text="Use the form below to give someone administrator rights on one computer for a limited time." />
            @else
                <div class="ds-table-wrap">
                    <table class="ds-table"><thead><tr><th>Computer</th><th>Account</th><th>For</th><th>Why</th><th>Status</th><th>Ends</th><th></th></tr></thead><tbody>
                    @foreach($grants as $g)
                        <tr data-grant="{{ $g->id }}">
                            <td>{{ $devices[$g->device_id]->hostname ?? $g->device_id }}</td><td>{{ $g->account }}</td><td>{{ $g->minutes }} min</td>
                            <td class="text-xs">{{ $g->reason }}@if($g->ticket)<span class="block text-slate-500">Ticket {{ $g->ticket }}</span>@endif
                                <span class="block text-slate-500"><span>Asked by</span> <span translate="no">{{ $users[$g->requested_by]->name ?? '?' }}</span>@if($g->decided_by) &middot; <span>decided by</span> <span translate="no">{{ $users[$g->decided_by]->name ?? '?' }}</span>@endif</span></td>
                            <td><x-ui.badge :tone="$tones[$g->status] ?? 'neutral'" :label="$g->status" />@if($g->last_error)<span class="block text-xs text-red-700">{{ $g->last_error }}</span>@endif</td>
                            <td class="text-xs">{{ $g->expires_at?->format('Y-m-d H:i') ?? '-' }}</td>
                            <td class="text-xs">
                                @if($g->status === 'requested' && $canApprove)
                                    <form method="POST" action="{{ route('admin.directory.access.decide', $g->id) }}" class="flex flex-wrap items-end gap-1">@csrf<x-ui.confirm-password /><x-ui.button type="submit" name="decision" value="approve" variant="primary" size="sm">Approve</x-ui.button><x-ui.button type="submit" name="decision" value="reject" size="sm">Reject</x-ui.button></form>
                                @endif
                                @if(in_array($g->status, ['requested', 'approved', 'active']) && $canRequest)
                                    <form method="POST" action="{{ route('admin.directory.access.revoke', $g->id) }}" class="mt-1" onsubmit="return confirm('{{ $g->status === 'requested' ? 'Cancel this request for administrator rights?' : 'Revoke these administrator rights? The computer removes them the next time it checks in.' }}');">@csrf<x-ui.button type="submit" variant="danger" size="sm">{{ ['active' => 'Revoke now', 'approved' => 'Revoke'][$g->status] ?? 'Cancel request' }}</x-ui.button></form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody></table>
                </div>
            @endif
        </x-ui.card>

        @if($canRequest)
            <x-ui.card title="Give temporary administrator rights" icon="shield-check">
                <form method="POST" action="{{ route('admin.directory.access.request') }}" class="grid gap-3 md:grid-cols-3">
                    @csrf
                    <div><label class="ds-label">Computer *</label><select name="device_id" required class="ds-input @error('device_id') is-invalid @enderror"><option value="">Choose...</option>@foreach($allDevices as $d)<option value="{{ $d->id }}" @selected(old('device_id') === $d->id)>{{ $d->hostname }}</option>@endforeach</select><x-ui.field-error name="device_id" /></div>
                    <div><label class="ds-label">Person from the directory</label><select name="directory_user_id" class="ds-input @error('directory_user_id') is-invalid @enderror"><option value="">(type an account below)</option>@foreach($people as $p)<option value="{{ $p->id }}" @selected(old('directory_user_id') === $p->id)>{{ $p->username }}@if($p->display_name) - {{ $p->display_name }}@endif</option>@endforeach</select><x-ui.field-error name="directory_user_id" /></div>
                    <div><label class="ds-label">...or account name</label><input name="account" value="{{ old('account') }}" maxlength="130" placeholder="alice or LAB\alice" class="ds-input @error('account') is-invalid @enderror"><x-ui.field-error name="account" /></div>
                    <div><label class="ds-label">Minutes *</label><input type="number" name="minutes" min="5" max="1440" value="{{ old('minutes', 60) }}" required class="ds-input @error('minutes') is-invalid @enderror"><x-ui.field-error name="minutes" /></div>
                    <div><label class="ds-label">Ticket (optional)</label><input name="ticket" value="{{ old('ticket') }}" maxlength="120" class="ds-input @error('ticket') is-invalid @enderror"><x-ui.field-error name="ticket" /></div>
                    <div><label class="ds-label">Why *</label><input name="reason" value="{{ old('reason') }}" required maxlength="1000" class="ds-input @error('reason') is-invalid @enderror"><x-ui.field-error name="reason" /></div>
                    <x-ui.confirm-password />
                    <div class="md:col-span-3"><x-ui.button type="submit" variant="primary" icon="shield-check">Give the rights</x-ui.button></div>
                </form>
            </x-ui.card>
        @endif
    </div>
</x-admin-layout>
