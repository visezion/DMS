@php
    $choiceLabels = [
        'none' => 'Do not restart: apply from the next restart',
        'now' => 'Restart as soon as the device receives the command (after the delay)',
        'if_no_users' => 'Restart when nobody is signed in (retried until the 24-hour limit)',
    ];
@endphp
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-restart-timing>
    <h3 class="font-semibold text-slate-900">Restart</h3>
    <div class="mt-3 grid gap-3 sm:grid-cols-2">
        <div class="sm:col-span-2">
            <label for="rt-when" class="pr-label">When should the device restart?</label>
            <select id="rt-when" name="restart_when" class="pr-field">
                @foreach ($op->restartChoices as $choice)
                    <option value="{{ $choice }}" @selected($v['restart_when'] === $choice)>{{ $choiceLabels[$choice] }}</option>
                @endforeach
            </select>
            @error('restart_when')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="rt-delay" class="pr-label">Warning time before the restart (seconds, 0-3600)</label>
            <input id="rt-delay" type="number" name="restart_delay" min="0" max="3600" value="{{ $v['restart_delay'] }}" class="pr-field">
            @error('restart_delay')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="rt-message" class="pr-label">Message shown to the user</label>
            <input id="rt-message" type="text" name="restart_message" maxlength="500" value="{{ $v['restart_message'] }}" class="pr-field">
            @error('restart_message')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
    </div>
    <p class="pr-hint">The delay and the message only matter when a restart is requested. A device that restarted more than four times in an hour refuses another engine-requested restart (restart-loop guard).</p>
</section>
