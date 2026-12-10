@php $modes = \App\Services\Remote\RemoteRules::MODES; @endphp
<x-remote.page title="Rules per group" description="When the user must agree" help="Decide when the person at the computer must agree. A computer in several groups gets the strictest rule. With no rule at all, DMS always asks the person at the PC.">
    @php
        $rows = [['id' => null, 'name' => 'Default (computers with no group rule)', 'policy' => $default]];
        foreach ($groups as $g) { $rows[] = ['id' => $g->id, 'name' => $g->name, 'policy' => $groupPolicies[$g->id] ?? null]; }
    @endphp
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-remote-rules>
        <div class="divide-y divide-slate-100">
            @foreach ($rows as $row)
                @php $p = $row['policy']; @endphp
                <form method="post" action="{{ route('admin.remote.rules.save') }}" class="grid gap-2 py-3 md:grid-cols-6 md:items-end" data-rule-row>
                    @csrf
                    <input type="hidden" name="device_group_id" value="{{ $row['id'] }}">
                    <div class="md:col-span-2"><p class="text-sm font-medium text-slate-900" @if ($row['id']) translate="no" @endif>{{ $row['name'] }}</p><p class="text-xs text-slate-500">{{ $p ? 'Rule set' : 'No rule (asks the person at the PC)' }}</p></div>
                    <label class="text-xs text-slate-600 md:col-span-2">When someone connects
                        <select name="mode" class="w-full rounded border border-slate-300 px-2 py-1 text-sm" @disabled(! $can['settings'])>
                            @foreach ($modes as $k => $t)<option value="{{ $k }}" @selected(($p->mode ?? 'consent_required') === $k)>{{ $t }}</option>@endforeach
                        </select></label>
                    <label class="text-xs text-slate-600">Minutes allowed<input type="number" name="max_minutes" min="5" max="1440" value="{{ $p->max_minutes ?? 60 }}" class="w-full rounded border border-slate-300 px-2 py-1 text-sm" @disabled(! $can['settings'])></label>
                    <label class="flex items-center gap-2 text-xs text-slate-600"><input type="checkbox" name="require_approval" value="1" @checked($p && $p->require_approval) @disabled(! $can['settings'])> Technician confirms with their password</label>
                    @if ($can['settings'])
                        <div class="flex gap-2"><button class="rounded-lg bg-slate-900 px-3 py-1.5 text-sm text-white" type="submit">Save</button></div>
                    @endif
                </form>
                @if ($p && $can['settings'])
                    <form method="post" action="{{ route('admin.remote.rules.delete', ['id' => $p->id]) }}" class="pb-2" onsubmit="return confirm('Remove this rule? The group then follows the default rule.');">@csrf<button class="text-xs underline" type="submit">Remove this rule</button></form>
                @endif
            @endforeach
        </div>
        <p class="mt-3 text-xs text-slate-500">"Allowed without asking" only works for technicians who hold the "remote.unattended" permission; everyone else is still asked.</p>
    </section>
</x-remote.page>
