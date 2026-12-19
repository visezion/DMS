@php
    $isNew = ! $program->exists;
    $exeText = old('match_exe', implode(', ', (array) $program->match_exe));
@endphp
<x-software-usage.page :title="$isNew ? 'Add a licensed program' : 'Edit a licensed program'" description="How it is recognized and how many seats" :showPeriod="false">
    {{-- Modern view only: the setup sheet (partials/modern-desk/software-usage-form); it hides the classic cards marked data-suform-classic. --}}
    @include('partials.modern-desk.assets-kit')
    @include('partials.modern-desk.software-usage-form')
    <x-ui.card title="Program" icon="package" data-suform-classic>
        <form method="post" action="{{ $isNew ? route('admin.software-usage.store') : route('admin.software-usage.update', ['programId' => $program->id]) }}" class="space-y-4" data-program-form>@csrf
            <label class="block text-sm font-medium">Name
                <input name="name" value="{{ old('name', $program->name) }}" maxlength="120" required class="mt-1 block w-full max-w-md rounded border-slate-300 text-sm">
                <span class="mt-1 block text-xs font-normal text-slate-500">For example the product name as you know it.</span>
            </label>
            <label class="block text-sm font-medium">Program file names
                <input name="match_exe" value="{{ $exeText }}" maxlength="1000" required class="mt-1 block w-full max-w-md rounded border-slate-300 font-mono text-sm" placeholder="stats.exe, spssengine.exe">
                <span class="mt-1 block text-xs font-normal text-slate-500">One or more file names, separated by commas. Capital letters do not matter. Use the All programs tab to see the real names.</span>
            </label>
            <label class="block text-sm font-medium">Path text (optional)
                <input name="match_path_contains" value="{{ old('match_path_contains', $program->match_path_contains) }}" maxlength="200" class="mt-1 block w-full max-w-md rounded border-slate-300 text-sm" placeholder="IBM\SPSS">
                <span class="mt-1 block text-xs font-normal text-slate-500">Only count the file when its folder path contains this text. Use it when other programs share the same file name.</span>
            </label>
            <label class="block text-sm font-medium">Installed software name (optional)
                <input name="match_name_contains" value="{{ old('match_name_contains', $program->match_name_contains) }}" maxlength="200" class="mt-1 block w-full max-w-md rounded border-slate-300 text-sm" placeholder="IBM SPSS Statistics">
                <span class="mt-1 block text-xs font-normal text-slate-500">Part of the name Windows lists the program under in installed software. DMS uses it to count the PCs where the program is installed. Without it, installed counts stay unknown.</span>
            </label>
            <div class="flex flex-wrap gap-4">
                <label class="block text-sm font-medium">Seats owned (optional)
                    <input type="number" name="seats_owned" min="0" max="1000000" value="{{ old('seats_owned', $program->seats_owned) }}" class="mt-1 block w-36 rounded border-slate-300 text-sm">
                </label>
                <label class="block text-sm font-medium">Cost per seat (optional)
                    <input type="number" name="cost_per_seat" min="0" step="0.01" value="{{ old('cost_per_seat', $program->cost_per_seat) }}" class="mt-1 block w-36 rounded border-slate-300 text-sm">
                    @if ($currency !== '')<span class="mt-1 block text-xs font-normal text-slate-500"><span>In</span> <span translate="no">{{ $currency }}</span></span>@endif
                </label>
            </div>
            <label class="block text-sm font-medium">Notes (optional)
                <textarea name="notes" rows="3" maxlength="1000" class="mt-1 block w-full max-w-md rounded border-slate-300 text-sm">{{ old('notes', $program->notes) }}</textarea>
            </label>
            <div class="flex gap-2">
                <x-ui.button variant="primary" type="submit">Save</x-ui.button>
                <x-ui.button :href="$isNew ? route('admin.software-usage.index') : route('admin.software-usage.show', ['programId' => $program->id])">Cancel</x-ui.button>
            </div>
        </form>
    </x-ui.card>
    @unless ($isNew)
        <x-ui.card title="Delete this licensed program" description="Only the entry is removed. The recorded usage stays and the program still shows on the All programs tab." icon="trash-2" class="border-rose-300" data-suform-classic>
            <form method="post" action="{{ route('admin.software-usage.delete', ['programId' => $program->id]) }}"onsubmit="return confirm('{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('Delete this licensed program?', app()->getLocale())['text'] }}');">@csrf
                <x-ui.button variant="danger" size="sm" icon="trash-2" type="submit">Delete</x-ui.button>
            </form>
        </x-ui.card>
    @endunless
</x-software-usage.page>
