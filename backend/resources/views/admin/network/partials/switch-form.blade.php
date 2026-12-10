<form method="post" action="{{ $action }}" class="mt-3 grid gap-2 sm:grid-cols-3">@csrf
    <label class="text-xs">Name<input name="name" required value="{{ old('name', $switch?->name) }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
    <label class="text-xs">Address (IPv4)<input name="address" required value="{{ old('address', $switch?->address) }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
    <label class="text-xs">SNMP port<input name="port" value="{{ old('port', $switch?->port ?? 161) }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
    <label class="text-xs">SNMP credentials
        <select name="snmp_credential_id" class="mt-1 w-full rounded border-slate-300 text-sm"><option value="">Choose...</option>@foreach ($credentials as $c)<option value="{{ $c->id }}" translate="no" @selected($switch?->snmp_credential_id === $c->id)>{{ $c->name }} ({{ $c->version }})</option>@endforeach</select></label>
    <label class="text-xs">Computer that reads it
        <select name="probe_device_id" class="mt-1 w-full rounded border-slate-300 text-sm"><option value="">Pick one automatically</option>@foreach ($probes as $d)<option value="{{ $d->id }}" translate="no" @selected($switch?->probe_device_id === $d->id)>{{ $d->hostname }}</option>@endforeach</select></label>
    <label class="text-xs">Read every (minutes)<input name="poll_interval_minutes" value="{{ old('poll_interval_minutes', $switch?->poll_interval_minutes ?? 60) }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
    <label class="flex items-center gap-2 text-sm"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($switch?->enabled ?? true)> Read automatically</label>
    <div class="sm:col-span-3"><button class="pr-btn pr-btn-primary pr-btn-sm" type="submit">Save</button></div>
</form>
