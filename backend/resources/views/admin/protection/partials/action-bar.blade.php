{{--
    Action picker for lists, group members and one device. Must sit INSIDE a <form method="POST" action="actions.start">.
    Inputs: $ops (UiOperations::picker), $formId, optional $fixedDevice (a device id: the action applies to that one device),
            optional $bulkFilters + $bulkTotal + $bulkLabel (offers "all devices matching the filters"),
            optional $hideGroups (picker group keys not offered here, e.g. ['uwf'] on a PC whose Windows edition has no UWF).
    In lists the Microsoft UWF group is only shown while at least one ticked PC has a Windows edition with UWF (data-uwf="1" on its
    checkbox; a checkbox without the attribute counts as "may have it"), or when "all matching devices" is chosen. The server skips the
    PCs UWF cannot serve in any case.
--}}
@php
    $hideGroups = $hideGroups ?? [];
    $fixedDevice = $fixedDevice ?? null;
    $bulkFilters = $bulkFilters ?? null;
    $bulkTotal = $bulkTotal ?? null;
    $bulkLabel = $bulkLabel ?? 'Apply to all matching devices, not only the selected rows';
@endphp
@if (! empty($ops))
    <div class="rounded-xl border border-slate-200 bg-slate-50 p-3" data-action-bar>
        @csrf
        <input type="hidden" name="return_to" value="{{ url()->full() }}">
        @if ($fixedDevice)
            <input type="hidden" name="device_ids[]" value="{{ $fixedDevice }}">
        @endif
        @if ($bulkFilters !== null)
            @foreach ($bulkFilters as $filterKey => $filterValue)
                <input type="hidden" name="filters[{{ $filterKey }}]" value="{{ is_array($filterValue) ? implode(',', $filterValue) : (is_bool($filterValue) ? ($filterValue ? '1' : '0') : $filterValue) }}">
            @endforeach
        @endif
        <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-[14rem] flex-1">
                <label for="{{ $formId }}-op" class="pr-label">{{ $fixedDevice ? 'Other actions for this PC' : 'What should the selected PCs do?' }}</label>
                <select name="op" id="{{ $formId }}-op" class="pr-field" required>
                    <option value="">Choose what to do...</option>
                    @foreach ($ops as $groupKey => $group)
                        @continue(in_array($groupKey, $hideGroups, true))
                        <optgroup label="{{ \App\Support\Admin\UiText::t($group['label']) }}" data-op-group="{{ $groupKey }}">
                            @foreach ($group['ops'] as $operation)
                                <option value="{{ $operation->key }}" @disabled(! $operation->supported())@selected(($preselect ?? null) === $operation->key)>{{ $operation->label }}@unless ($operation->supported()) - not supported in this engine build @endunless</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
            </div>
            <div class="flex items-center gap-3">
                @unless ($fixedDevice)
                    <span class="text-xs text-slate-500" data-pr-count aria-live="polite">0 selected</span>
                @endunless
                <button type="submit" class="pr-btn pr-btn-primary" data-pr-submit>Continue</button>
            </div>
        </div>
        @if ($bulkFilters !== null && $bulkTotal !== null && $bulkTotal > 0)
            <label class="mt-3 flex items-start gap-2 text-xs text-slate-600">
                <input type="checkbox" name="all_matching" value="1" class="mt-0.5 rounded border-slate-300">
                <span>{{ $bulkLabel }} ({{ number_format($bulkTotal) }} {{ \Illuminate\Support\Str::plural('device', $bulkTotal) }}).</span>
            </label>
        @endif
        <p class="mt-2 text-[11px] text-slate-500">Before anything is sent you see exactly how many PCs are affected and give a reason. Options this engine build refuses are shown grayed out.</p>
    </div>

    @unless ($fixedDevice)
        <script>
            (function () {
                var form = document.getElementById(@json($formId));
                if (!form) { return; }
                var counter = form.querySelector('[data-pr-count]');
                var all = form.querySelector('input[name="all_matching"]');
                var submit = form.querySelector('[data-pr-submit]');
                function boxes() { return form.querySelectorAll('input[name="device_ids[]"]:not(:disabled)'); }
                // The device table, and its select-all box, come after this bar in the form: they are not in the page yet
                // when this script runs, so the box is looked up whenever it is needed, never once at load time.
                function master() { return form.querySelector('[data-pr-select-all]:not(:disabled)'); }
                // Microsoft UWF actions: only while a ticked PC has a Windows edition with UWF (or "all matching" is chosen).
                function syncUwf(anyUwf) {
                    var group = form.querySelector('select[name="op"] optgroup[data-op-group="uwf"]');
                    if (!group) { return; }
                    var show = anyUwf || !!(all && all.checked);
                    group.hidden = !show;
                    group.disabled = !show;
                    var select = group.parentNode;
                    if (!show && select.selectedOptions.length && select.selectedOptions[0].parentNode === group) { select.value = ''; }
                }
                function refresh() {
                    var n = 0;
                    var anyUwf = false;
                    boxes().forEach(function (b) {
                        if (b.checked) { n++; if (b.getAttribute('data-uwf') !== '0') { anyUwf = true; } }
                    });
                    if (counter) { counter.textContent = counter.textContent.replace(/^\d+/, String(n)); }
                    if (submit) { submit.disabled = !(n > 0 || (all && all.checked)); }
                    var m = master();
                    if (m) { m.checked = n > 0 && n === boxes().length; }
                    syncUwf(anyUwf);
                }
                form.addEventListener('change', function (event) {
                    var m = master();
                    if (m && event.target === m) {
                        boxes().forEach(function (b) { b.checked = m.checked; });
                    }
                    refresh();
                });
                refresh();
                document.addEventListener('DOMContentLoaded', refresh);
            })();
        </script>
    @endunless
@endif
