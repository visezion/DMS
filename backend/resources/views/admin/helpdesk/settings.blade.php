<x-helpdesk.page title="Helpdesk settings" description="SLA targets and request form" help="SLA targets, tickets that DMS opens by itself, and the request form for people who cannot sign in to DMS.">
    {{-- Modern view only: the restyle of this sheet (partials/modern-desk/helpdesk-forms). --}}
    @include('partials.modern-desk.helpdesk-forms')
    <div class="space-y-5" data-hd-settings>
    <x-ui.card title="SLA targets" icon="clock" data-sla-settings>
        <p class="text-sm text-slate-600">Minutes from when the ticket is created (calendar time, no business-hours calendar). Leave a field empty for no target; with no target a ticket has no due time and cannot breach.</p>
        <form method="post" action="{{ route('admin.helpdesk.settings.sla') }}" class="mt-3">@csrf
            <div class="ds-table-wrap overflow-x-auto"><table class="ds-table max-w-xl"><thead><tr><th>Priority</th><th>First response (minutes)</th><th>Resolution (minutes)</th></tr></thead><tbody>
                @foreach (\App\Models\Helpdesk\Ticket::PRIORITIES as $k => $l)
                    <tr><td>{{ $l }}</td><td><input class="pr-field w-full" type="number" min="1" max="525600" name="sla[{{ $k }}][response_minutes]" value="{{ old('sla.'.$k.'.response_minutes', $sla[$k]['response_minutes']) }}"></td><td><input class="pr-field w-full" type="number" min="1" max="525600" name="sla[{{ $k }}][resolve_minutes]" value="{{ old('sla.'.$k.'.resolve_minutes', $sla[$k]['resolve_minutes']) }}"></td></tr>
                @endforeach
            </tbody></table></div>
            <x-ui.button class="mt-3" variant="primary" type="submit" icon="save">Save SLA targets</x-ui.button>
        </form>
    </x-ui.card>
    {{-- The automatic-ticket form was the one that was sent when a priority came back: keep its checkboxes as typed. --}}
    @php $autoOld = old('priority') !== null; @endphp
    <x-ui.card title="Automatic tickets" icon="bell">
        <p class="text-sm text-slate-600">Critical Workstation Protection events, critical agent security events and patch failures open an incident. A repeat of the same event on the same device adds to the open ticket instead of opening another.</p>
        <form method="post" action="{{ route('admin.helpdesk.settings.auto') }}" class="mt-3 space-y-2 text-sm" data-switches>@csrf
            <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="enabled" value="1" @checked($autoOld ? old('enabled') : $auto['enabled'])> Create tickets automatically</label>
            <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="protection" value="1" @checked($autoOld ? old('protection') : $auto['protection'])> From critical protection events</label>
            <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="security" value="1" @checked($autoOld ? old('security') : $auto['security'])> From critical agent security events</label>
            <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="patch" value="1" @checked($autoOld ? old('patch') : $auto['patch'])> From patch failures</label>
            <label class="block text-xs text-slate-600">Priority of these tickets<select name="priority" class="pr-field">@foreach (\App\Models\Helpdesk\Ticket::PRIORITIES as $k => $l)<option value="{{ $k }}" @selected(old('priority', $auto['priority']) === $k)>{{ $l }}</option>@endforeach</select></label>
            <x-ui.button variant="primary" type="submit" icon="save">Save</x-ui.button>
        </form>
    </x-ui.card>
    <x-ui.card title="Request form for people" icon="link" data-self-service-settings>
        <p class="text-sm text-slate-600">DMS has no sign-in for end users, so the form is protected by a secret link you share with your organization (intranet, e-mail signature). It is rate limited, has a hidden trap field and never confirms whether an address or ticket exists. Create a new link to cancel the old one.</p>
        @if ($newLink)
            <x-ui.alert class="mt-3" tone="success" data-new-link><p class="font-semibold">Copy this link now. It is shown only once.</p><p class="mt-1 break-all"><code>{{ $newLink }}</code></p></x-ui.alert>
        @endif
        <form method="post" action="{{ route('admin.helpdesk.settings.self') }}" class="mt-3 space-y-2 text-sm" data-switches>@csrf
            <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="enabled" value="1" @checked($selfService['enabled'])> Accept requests through the form</label>
            @if ($selfService['configured'])<p class="text-xs text-slate-500"><span>A link exists. It starts with</span> <code translate="no">{{ $selfService['hint'] }}</code></p>@endif
            <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="rotate" value="1"> Create a new link (the current one stops working)</label>
            <x-ui.button variant="primary" type="submit" icon="save">Save</x-ui.button>
        </form>
    </x-ui.card>
    </div>
</x-helpdesk.page>
