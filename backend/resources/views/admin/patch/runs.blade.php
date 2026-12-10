@php $tone = ['awaiting_approval' => 'amber', 'scheduled' => 'sky', 'running' => 'sky', 'needs_attention' => 'rose', 'completed' => 'emerald', 'cancelled' => 'slate', 'rejected' => 'slate']; @endphp
<x-patch.page title="Patch runs" description="Installs inside a time window" help="A patch run installs approved updates inside a window. Protected PCs are thawed first, checked after the install, and frozen again only when everything is fine.">
    @if ($can['run'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-new-run>
            <h3 class="text-lg font-semibold text-slate-900">Schedule a patch run</h3>
            <p class="mt-1 text-sm text-slate-600">A run that includes protected PCs restarts them, so you confirm it with your password and it is approved at once.</p>
            <form method="post" action="{{ route('admin.patch.runs.store') }}" class="mt-3 grid gap-3 md:grid-cols-2">
                @csrf
                <label class="text-xs text-slate-600">Name<input class="pr-field w-full" name="name" maxlength="120" placeholder="Patch Tuesday, pilot"></label>
                <label class="text-xs text-slate-600">Patch
                    <select name="target" class="pr-field w-full" required>
                        <option value="">Choose...</option>
                        @foreach ($rings as $ring)<option value="ring:{{ $ring->id }}">Ring: {{ $ring->name }}</option>@endforeach
                        @foreach ($groups as $g)<option value="group:{{ $g->id }}">Group: {{ $g->name }}</option>@endforeach
                    </select>
                </label>
                <label class="text-xs text-slate-600">Window opens (empty = now)<input class="pr-field w-full" type="datetime-local" name="window_start"></label>
                <label class="text-xs text-slate-600">Window length (minutes, 30 to 1440)<input class="pr-field w-full" type="number" name="window_minutes" value="{{ config('patch.default_window_minutes') }}" min="30" max="1440"></label>
                <label class="text-xs text-slate-600">If a PC fails the check
                    <select name="on_failure" class="pr-field w-full">
                        <option value="keep_maintenance">Keep it unfrozen and alert me (recommended)</option>
                        <option value="refreeze_anyway">Freeze it anyway and alert me</option>
                    </select>
                </label>
                <label class="text-xs text-slate-600">Restarts allowed per PC (0 to 3)<input class="pr-field w-full" type="number" name="max_reboot_cycles" value="2" min="0" max="3"></label>
                <label class="flex items-center gap-2 text-sm text-slate-700 md:col-span-2"><input type="checkbox" name="allow_reboot" value="1" checked> Restart PCs when Windows needs it to finish an update</label>
                <x-ui.confirm-password class="md:col-span-2" />
                <div class="md:col-span-2"><button type="submit" class="pr-btn pr-btn-primary pr-btn-sm">Schedule</button></div>
            </form>
        </section>
    @endif
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-runs>
        <h3 class="text-lg font-semibold text-slate-900">Runs</h3>
        @if ($runs->isEmpty())
            <x-protection.empty class="mt-4" title="No patch runs yet">Schedule one above when updates are approved.</x-protection.empty>
        @else
            <ul class="mt-3 divide-y divide-slate-100">
                @foreach ($runs as $run)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2" data-run-row>
                        <div><a class="font-medium text-slate-900 underline" translate="no" href="{{ route('admin.patch.runs.show', ['runId' => $run->id]) }}">{{ $run->name }}</a>
                            <p class="text-xs text-slate-500">Window {{ $run->window_start?->format('Y-m-d H:i') }} to {{ $run->window_end?->format($run->window_end?->isSameDay($run->window_start) ? 'H:i' : 'Y-m-d H:i') }}@if ($run->touches_protected), includes protected PCs @endif</p></div>
                        <x-protection.badge :tone="$tone[$run->status] ?? 'slate'">{{ str_replace('_', ' ', $run->status) }}</x-protection.badge>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</x-patch.page>
