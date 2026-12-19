{{--
    Maintenance task fields shared by the schedule form and the "maintenance now" review step.
    Inputs: $v (current values: task_packages[], task_script, task_script_run_as, task_script_timeout, task_inventory,
    task_continue_on_error), $packageOptions (list of {id,label}), $errors.
--}}
<fieldset class="space-y-4 rounded-xl border border-slate-200 bg-white p-4">
    <legend class="px-1 text-xs font-semibold text-slate-600">Tasks (at least one)</legend>

    <div>
        <label for="task-packages" class="pr-label">Install package versions</label>
        @if (empty($packageOptions))
            <p class="text-xs text-slate-500">No package version exists yet. Add software on the Software Packages page to install it in a maintenance window.</p>
        @else
            <select id="task-packages" name="task_packages[]" multiple size="{{ min(6, max(3, count($packageOptions))) }}" class="pr-field">
                @foreach ($packageOptions as $option)
                    <option value="{{ $option['id'] }}" @selected(in_array($option['id'], (array) ($v['task_packages'] ?? []), true))>{{ $option['label'] }}</option>
                @endforeach
            </select>
            <p class="pr-hint">Hold Ctrl (or Cmd) to select several. They install in the order of the list.</p>
        @endif
        @error('task_packages.*')<p class="pr-error">{{ $message }}</p>@enderror
    </div>

    <div>
        <label for="task-script" class="pr-label">Run an approved script</label>
        <textarea id="task-script" name="task_script" rows="4" class="pr-field pr-mono text-xs" placeholder="PowerShell">{{ $v['task_script'] ?? '' }}</textarea>
        <div class="mt-2 grid gap-3 sm:grid-cols-2">
            <div>
                <label for="task-script-run-as" class="pr-label">Run as</label>
                <select id="task-script-run-as" name="task_script_run_as" class="pr-field">
                    @foreach (['system', 'elevated', 'default'] as $runAs)
                        <option value="{{ $runAs }}" @selected(($v['task_script_run_as'] ?? 'system') === $runAs)>{{ $runAs }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="task-script-timeout" class="pr-label">Timeout, seconds (30-3600)</label>
                <input id="task-script-timeout" type="number" name="task_script_timeout" min="30" max="3600" value="{{ $v['task_script_timeout'] ?? 300 }}" class="pr-field">
            </div>
        </div>
        <p class="pr-hint">A script runs only if its SHA-256 is on the approved script list (or auto-allow is on). If it is not, the error shows the hash to approve.</p>
        @error('task_script')<p class="pr-error">{{ $message }}</p>@enderror
    </div>

    <label class="flex items-start gap-2 text-sm ps-switch"><input type="checkbox" name="task_inventory" value="1" class="mt-1 rounded border-slate-300 mu-switch" @checked(! empty($v['task_inventory']))><span>Refresh the software inventory at the end</span></label>
    <label class="flex items-start gap-2 text-sm ps-switch"><input type="checkbox" name="task_continue_on_error" value="1" class="mt-1 rounded border-slate-300 mu-switch" @checked(! empty($v['task_continue_on_error']))><span>Keep going when a task fails (otherwise the first failure stops the remaining tasks; the device is frozen again either way)</span></label>
</fieldset>
