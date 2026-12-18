<x-admin-layout title="Local admin passwords" heading="Directory">
    @php $tones = ['ok' => 'success', 'pending' => 'warning', 'rotating' => 'warning', 'failed' => 'danger']; @endphp
    @include('admin.directory.partials.subnav', ['title' => 'Local administrator passwords', 'description' => 'Unique local admin passwords', 'help' => 'DMS sets a different random password for a local administrator account on each computer, keeps it encrypted, and changes it again after use. Windows LAPS cannot do this without Active Directory or Entra, so DMS does it itself.'])
    @include('partials.modern-desk.directory-kit')
    @include('partials.modern-desk.directory-laps')

    <div class="space-y-6" data-dir-classic>
        <x-ui.card title="Managed accounts" icon="key-round" flush>
            @if($accounts->count() === 0)
                <x-ui.empty icon="key-round" title="No account is managed yet." text="Choose a computer and an account name below to start managing its password." />
            @else
                <div class="ds-table-wrap">
                    <table class="ds-table"><thead><tr><th>Computer</th><th>Account</th><th>Status</th><th>Changed</th><th>Next change</th><th></th></tr></thead><tbody>
                    @foreach($accounts as $a)
                        <tr>
                            <td>{{ $devices[$a->device_id]->hostname ?? $a->device_id }}</td><td>{{ $a->account_name }}</td>
                            <td><x-ui.badge :tone="$tones[$a->status] ?? 'neutral'" :label="$a->status" />@if($a->last_error)<span class="block text-xs text-red-700">{{ $a->last_error }}</span>@endif</td>
                            <td class="text-xs">{{ $a->rotated_at?->diffForHumans() ?? 'not yet' }}</td><td class="text-xs">{{ $a->next_rotation_at?->diffForHumans() ?? '-' }}</td>
                            <td><a class="text-skyline underline text-xs" href="{{ route('admin.directory.laps.show', $a->id) }}">Open</a></td>
                        </tr>
                    @endforeach
                    </tbody></table>
                </div>
                <div class="p-4">{{ $accounts->links() }}</div>
            @endif
        </x-ui.card>

        @if($pending->isNotEmpty() && $canApprove)
            <x-ui.card title="Waiting for your decision" icon="clock">
                @foreach($pending as $p)
                    <form method="POST" action="{{ route('admin.directory.laps.decide', $p->id) }}" class="border-b py-2 text-sm flex flex-wrap items-center gap-2" style="border-color: var(--ds-border)">@csrf
                        <span class="flex-1">{{ $p->reason }}</span>
                        <input name="note" placeholder="Note (optional)" class="ds-input" style="width:auto">
                        <x-ui.confirm-password />
                        <x-ui.button type="submit" name="decision" value="approve" variant="primary" size="sm" icon="check">Approve</x-ui.button>
                        <x-ui.button type="submit" name="decision" value="reject" size="sm">Reject</x-ui.button></form>
                @endforeach
            </x-ui.card>
        @endif

        @if($canManage)
            <x-ui.card title="Manage a local administrator account" icon="plus">
                <form method="POST" action="{{ route('admin.directory.laps.enroll') }}" class="grid gap-3 md:grid-cols-4">
                    @csrf
                    <div><label class="ds-label">Computer *</label><select name="device_id" required class="ds-input @error('device_id') is-invalid @enderror"><option value="">Choose...</option>@foreach($allDevices as $d)<option value="{{ $d->id }}" @selected(old('device_id') === $d->id)>{{ $d->hostname }}</option>@endforeach</select><x-ui.field-error name="device_id" /></div>
                    <div><label class="ds-label">Account name *</label><input name="account_name" value="{{ old('account_name') }}" required maxlength="64" placeholder="dmsadmin" class="ds-input @error('account_name') is-invalid @enderror"><x-ui.field-error name="account_name" /></div>
                    <div><label class="ds-label">Change every (hours)</label><input type="number" name="interval_hours" value="{{ old('interval_hours') }}" min="1" max="8760" placeholder="720" class="ds-input @error('interval_hours') is-invalid @enderror"><x-ui.field-error name="interval_hours" /></div>
                    <div class="flex items-end"><x-ui.button type="submit" variant="primary" icon="play">Start managing</x-ui.button></div>
                    <p class="text-xs text-slate-600 md:col-span-4">Use a dedicated account that DMS owns. The account must already exist on the computer, or be created by your imaging process; DMS only changes its password. The built-in Administrator account is not special-cased here: name it explicitly if you want it managed.</p>
                </form>
            </x-ui.card>
        @endif
    </div>
</x-admin-layout>
