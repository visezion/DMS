@php $tone = ['awaiting_approval' => 'warning', 'scheduled' => 'info', 'running' => 'info', 'needs_attention' => 'danger', 'completed' => 'success', 'cancelled' => 'neutral', 'rejected' => 'neutral']; @endphp
<x-patch.page title="Patch runs" description="Installs inside a time window" help="A patch run installs approved updates inside a window. Protected PCs are thawed first, checked after the install, and frozen again only when everything is fine.">
    @php $opsSheetOpen = $errors->any() || old('target') !== null || session('patch_error') !== null; @endphp
    @include('partials.modern-desk.ops-patch-runs')
    @if ($can['run'])
        <x-ui.card title="Schedule a patch run" description="A run that includes protected PCs restarts them, so you confirm it with your password and it is approved at once." icon="calendar-clock" data-new-run data-ops-compose aria-hidden="false">
            <div class="mu-only ops-sheet-head"><strong>Schedule a patch run</strong><button type="button" class="ops-btn ops-btn--sm" data-ops-compose-close><x-icon name="x" :size="14" /> <span>Close</span></button></div>
            <form method="post" action="{{ route('admin.patch.runs.store') }}" class="grid gap-3 md:grid-cols-2">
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
                <div class="md:col-span-2"><x-ui.button variant="primary" size="sm" icon="calendar-clock" type="submit">Schedule</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif
    <x-ui.card title="Runs" icon="history" data-runs>
        @if ($runs->isEmpty())
            <x-ui.empty icon="calendar-clock" title="No patch runs yet" text="Schedule one above when updates are approved." data-empty-state />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($runs as $run)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2" data-run-row data-state="{{ $run->status }}" style="--i: {{ min($loop->index, 14) }}">
                        <span class="mu-only ops-spine" aria-hidden="true"></span>
                        <div><a class="font-medium text-slate-900 underline" translate="no" href="{{ route('admin.patch.runs.show', ['runId' => $run->id]) }}">{{ $run->name }}</a>
                            <p class="text-xs text-slate-500">Window {{ $run->window_start?->format('Y-m-d H:i') }} to {{ $run->window_end?->format($run->window_end?->isSameDay($run->window_start) ? 'H:i' : 'Y-m-d H:i') }}@if ($run->touches_protected), includes protected PCs @endif</p></div>
                        <x-ui.badge :tone="$tone[$run->status] ?? 'neutral'">{{ str_replace('_', ' ', $run->status) }}</x-ui.badge>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>
</x-patch.page>
