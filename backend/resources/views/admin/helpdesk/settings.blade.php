<x-helpdesk.page title="Helpdesk settings" description="SLA targets and request form" help="SLA targets, tickets that DMS opens by itself, and the request form for people who cannot sign in to DMS.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-sla-settings>
        <h3 class="text-lg font-semibold text-slate-900">SLA targets</h3>
        <p class="text-sm text-slate-600">Minutes from when the ticket is created (calendar time, no business-hours calendar). Leave a field empty for no target; with no target a ticket has no due time and cannot breach.</p>
        <form method="post" action="{{ route('admin.helpdesk.settings.sla') }}" class="mt-3">@csrf
            <div class="overflow-x-auto"><table class="pr-table w-full max-w-xl text-sm"><thead><tr><th>Priority</th><th>First response (minutes)</th><th>Resolution (minutes)</th></tr></thead><tbody>
                @foreach (\App\Models\Helpdesk\Ticket::PRIORITIES as $k => $l)
                    <tr><td>{{ $l }}</td><td><input class="pr-field w-full" type="number" min="1" max="525600" name="sla[{{ $k }}][response_minutes]" value="{{ old('sla.'.$k.'.response_minutes', $sla[$k]['response_minutes']) }}"></td><td><input class="pr-field w-full" type="number" min="1" max="525600" name="sla[{{ $k }}][resolve_minutes]" value="{{ old('sla.'.$k.'.resolve_minutes', $sla[$k]['resolve_minutes']) }}"></td></tr>
                @endforeach
            </tbody></table></div>
            <button class="pr-btn mt-3" type="submit">Save SLA targets</button>
        </form>
    </section>
    {{-- The automatic-ticket form was the one that was sent when a priority came back: keep its checkboxes as typed. --}}
    @php $autoOld = old('priority') !== null; @endphp
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 class="text-lg font-semibold text-slate-900">Automatic tickets</h3>
        <p class="text-sm text-slate-600">Critical Workstation Protection events, critical agent security events and patch failures open an incident. A repeat of the same event on the same device adds to the open ticket instead of opening another.</p>
        <form method="post" action="{{ route('admin.helpdesk.settings.auto') }}" class="mt-3 space-y-2 text-sm">@csrf
            <label class="flex items-center gap-2"><input type="checkbox" name="enabled" value="1" @checked($autoOld ? old('enabled') : $auto['enabled'])> Create tickets automatically</label>
            <label class="flex items-center gap-2"><input type="checkbox" name="protection" value="1" @checked($autoOld ? old('protection') : $auto['protection'])> From critical protection events</label>
            <label class="flex items-center gap-2"><input type="checkbox" name="security" value="1" @checked($autoOld ? old('security') : $auto['security'])> From critical agent security events</label>
            <label class="flex items-center gap-2"><input type="checkbox" name="patch" value="1" @checked($autoOld ? old('patch') : $auto['patch'])> From patch failures</label>
            <label class="block text-xs text-slate-600">Priority of these tickets<select name="priority" class="pr-field">@foreach (\App\Models\Helpdesk\Ticket::PRIORITIES as $k => $l)<option value="{{ $k }}" @selected(old('priority', $auto['priority']) === $k)>{{ $l }}</option>@endforeach</select></label>
            <button class="pr-btn" type="submit">Save</button>
        </form>
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-self-service-settings>
        <h3 class="text-lg font-semibold text-slate-900">Request form for people</h3>
        <p class="text-sm text-slate-600">DMS has no sign-in for end users, so the form is protected by a secret link you share with your organisation (intranet, e-mail signature). It is rate limited, has a hidden trap field and never confirms whether an address or ticket exists. Create a new link to cancel the old one.</p>
        @if ($newLink)
            <div class="mt-3 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-950" data-new-link><p class="font-semibold">Copy this link now. It is shown only once.</p><p class="mt-1 break-all"><code>{{ $newLink }}</code></p></div>
        @endif
        <form method="post" action="{{ route('admin.helpdesk.settings.self') }}" class="mt-3 space-y-2 text-sm">@csrf
            <label class="flex items-center gap-2"><input type="checkbox" name="enabled" value="1" @checked($selfService['enabled'])> Accept requests through the form</label>
            @if ($selfService['configured'])<p class="text-xs text-slate-500"><span>A link exists. It starts with</span> <code translate="no">{{ $selfService['hint'] }}</code></p>@endif
            <label class="flex items-center gap-2"><input type="checkbox" name="rotate" value="1"> Create a new link (the current one stops working)</label>
            <button class="pr-btn" type="submit">Save</button>
        </form>
    </section>
</x-helpdesk.page>
