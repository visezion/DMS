<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <h3 class="font-semibold text-slate-900">How many restarts stay thawed</h3>
    <div class="mt-3 max-w-xs">
        <label for="tr-restarts" class="pr-label">Number of restarts (1-50)</label>
        <input id="tr-restarts" type="number" name="restarts" min="1" max="50" value="{{ $v['restarts'] }}" class="pr-field" required>
        @error('restarts')<p class="pr-error">{{ $message }}</p>@enderror
    </div>
    <p class="pr-hint">The device stays thawed for the chosen number of boots and is frozen again at the boot after the last one. The count goes down once per new boot, never for a restart of the engine inside a boot.</p>
</section>
