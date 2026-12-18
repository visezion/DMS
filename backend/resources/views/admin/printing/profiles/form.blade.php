@php
    use App\Services\Printing\PrintCaptureService;
    use App\Services\Printing\PrintSettings;
    $editing = $profile->exists;
    $canEdit = $can['manage'];
    $v = fn (string $k, $default = '') => old($k, $profile->{$k} ?? $default);
    $chosen = function (string $printerId) use ($rows, $newPrinterId) {
        $old = old('printers.'.$printerId.'.include');
        if ($old !== null) { return in_array($old, ['1', 'on'], true); }
        return $rows->has($printerId) || $printerId === $newPrinterId;
    };
    $setting = function (string $printerId, string $key) use ($rows) {
        $old = old('printers.'.$printerId.'.settings.'.$key);
        if ($old !== null) { return is_array($old) ? '' : (string) $old; }
        $s = (array) ($rows->get($printerId)?->settings ?? []);
        if (! array_key_exists($key, $s)) { return ''; }
        $value = $s[$key];
        if (is_bool($value)) { return $value ? '1' : '0'; }
        if (is_array($value)) { return ($value['ns'] ?? '').'|'.($value['name'] ?? ''); }
        return (string) $value;
    };
    $vendorValue = function (string $printerId, int $index, string $featureKey) use ($rows) {
        // Old input is read by array lookup: a namespace has dots, which old('a.b.c') would split.
        $oldList = old('printers');
        if (is_array($oldList) && isset($oldList[$printerId])) {
            $pair = $oldList[$printerId]['settings']['vendor'][$index] ?? null;
            return is_array($pair) && ($pair['feature'] ?? null) === $featureKey ? (string) ($pair['option'] ?? '') : '';
        }
        foreach ((array) ($rows->get($printerId)?->settings['vendor'] ?? []) as $pair) {
            if (($pair['feature']['ns'] ?? '').'|'.($pair['feature']['name'] ?? '') === $featureKey) { return ($pair['option']['ns'] ?? '').'|'.($pair['option']['name'] ?? ''); }
        }
        return '';
    };
    $labels = [
        'color' => ['color' => 'Color', 'mono' => 'Black and white', 'grayscale' => 'Grayscale'],
        'duplex' => ['one_sided' => 'One-sided', 'long_edge' => 'Two-sided, flip on long edge', 'short_edge' => 'Two-sided, flip on short edge'],
        'orientation' => ['portrait' => 'Portrait', 'landscape' => 'Landscape'],
        'quality' => ['draft' => 'Draft', 'normal' => 'Normal', 'high' => 'High'],
    ];
    $presetsJson = collect($presets)->map(fn ($p) => $p['settings'])->all();
    $bc = fn (string $k): string => $errors->has($k) ? 'border-rose-500' : 'border-slate-300';
    $printerErrors = collect($errors->getBag('default')->messages())->filter(fn ($m, $k) => str_starts_with((string) $k, 'printers'))->flatten()->unique()->values();
@endphp
<x-printing.page :title="$editing ? 'Print profile' : 'New print profile'" description="Which printers PCs get and how they print" :link-errors="true">
    @include('partials.modern-desk.printing-profile-form')
    @if ($editing && $rows->isEmpty())
        <section class="ds-alert" data-tone="warning" data-profile-no-printers role="status"><x-icon name="triangle-alert" :size="16" class="mt-0.5" /><div class="min-w-0">
            <p class="font-semibold">This profile has no printers.</p>
            <p class="mt-1">PCs that get it receive no printer from it. Tick printers in step 2 and save.</p>
        </div></section>
    @endif

    @if ($canEdit)
        <section class="ds-card p-5" data-quick-add>
            <h3 class="ds-card__title"><x-icon name="link" :size="16" /><span>Missing a printer? Add it by its address</span></h3>
            <p class="mt-1 text-sm text-slate-600">Paste the address you see on a PC or on the print server. Then tick it below.</p>
            <p class="mt-1 text-xs text-slate-600"><span>Examples:</span> <code>http://print.example.org:631/printers/lab1</code> <code>ipps://print.example.org/printers/lab1</code> <code>\\print.example.org\lab1</code></p>
            <form method="post" action="{{ route('admin.printing.profiles.quick-add') }}" class="mt-3 grid gap-2 sm:grid-cols-5">@csrf
                <label class="text-xs sm:col-span-3">Printer address<input name="address" value="{{ old('address') }}" required maxlength="450" class="mt-1 w-full rounded {{ $bc('address') }} text-sm" placeholder="http://print.example.org:631/printers/lab1"><x-printing.field-error name="address" /></label>
                <label class="text-xs">Name on the PCs (optional)<input name="printer_name" value="{{ old('printer_name') }}" maxlength="64" class="mt-1 w-full rounded {{ $bc('printer_name') }} text-sm"><x-printing.field-error name="printer_name" /></label>
                <div class="flex items-end"><x-ui.button size="sm" type="submit" icon="plus">Add printer</x-ui.button></div>
            </form>
        </section>
    @endif

    <form method="post" action="{{ $editing ? route('admin.printing.profiles.update', ['profileId' => $profile->id]) : route('admin.printing.profiles.store') }}" class="space-y-5" data-profile-form>@csrf
        <fieldset @disabled(! $canEdit) class="space-y-5">
        <section class="ds-card p-5">
            <h3 class="ds-card__title"><x-icon name="tag" :size="16" /><span>Step 1.</span> <span>Name the profile</span></h3>
            <div class="mt-3 grid gap-3 sm:grid-cols-3">
                <label class="text-xs sm:col-span-2">Name<input id="field-name" name="name" value="{{ $v('name') }}" required maxlength="80" class="mt-1 w-full rounded {{ $bc('name') }} text-sm" placeholder="Computer labs, black and white" @error('name') aria-invalid="true" @enderror><x-printing.field-error name="name" /></label>
                <label class="text-xs">Priority (0 to 1000, higher wins)<input id="field-priority" name="priority" value="{{ $v('priority', 50) }}" inputmode="numeric" class="mt-1 w-full rounded {{ $bc('priority') }} text-sm" @error('priority') aria-invalid="true" @enderror><x-printing.field-error name="priority" /></label>
                <label class="text-xs sm:col-span-3">Description (optional)<input id="field-description" name="description" value="{{ $v('description') }}" maxlength="500" class="mt-1 w-full rounded {{ $bc('description') }} text-sm" @error('description') aria-invalid="true" @enderror><x-printing.field-error name="description" /></label>
                <label class="flex items-center gap-2 text-sm sm:col-span-3"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked((bool) $v('enabled', true))> Turned on (a turned off profile gives nothing to any PC)</label>
            </div>
        </section>

        <section id="field-printers" class="rounded-2xl border {{ $printerErrors->isNotEmpty() ? 'border-rose-500' : 'border-slate-200' }} bg-white p-5 shadow-sm" data-profile-printers>
            <h3 class="ds-card__title"><x-icon name="printer" :size="16" /><span>Step 2.</span> <span>Choose the printers and how they print</span></h3>
            <p class="mt-1 text-sm text-slate-600">Tick the printers the PCs get. For each one, pick a ready-made setting or choose the values yourself. "Leave as it is" keeps what the printer already has. These become the printer's defaults for everyone on the PC; people can still change them for one print job.</p>
            @foreach ($printerErrors as $printerError)<p class="mt-2 text-xs font-medium text-rose-700" data-field-error="printers" role="alert">{{ $printerError }}</p>@endforeach
            @if ($printers->isEmpty())
                <p class="mt-3 text-sm text-amber-800" data-no-printers>There are no printers yet. Add one by its address above, or on the Printers page.</p>
            @endif
            <div class="mt-3 space-y-3">
                @foreach ($printers as $printer)
                    @php
                        $pid = (string) $printer->id;
                        $capture = $captureFor[$pid] ?? null;
                        $bins = PrintCaptureService::optionsOf($capture, PrintCaptureService::TRAY_FEATURES);
                        $media = PrintCaptureService::optionsOf($capture, 'PageMediaType');
                        $vendor = PrintCaptureService::vendorFeatures($capture);
                        $isShared = $printer->kind === 'smb';
                    @endphp
                    <div class="rounded-xl border border-slate-200 p-3" data-printer-card="{{ $pid }}">
                        <label class="flex items-center gap-2 text-sm font-medium">
                            <input type="hidden" name="printers[{{ $pid }}][include]" value="0">
                            <input type="checkbox" name="printers[{{ $pid }}][include]" value="1" data-include @checked($chosen($pid))>
                            <span translate="no">{{ $printer->name }}</span>
                            <span class="text-xs font-normal text-slate-500">{{ \App\Services\Printing\PrintStatusText::kind($printer->kind) }}</span>
                            @unless ($printer->enabled)<x-ui.badge tone="neutral" label="Turned off" />@endunless
                        </label>
                        <div class="mt-3 space-y-3" data-settings>
                            @if ($isShared)
                                <p class="text-sm text-slate-600">This is a shared printer on a print server, so its settings come from the print server. Set them there.</p>
                            @else
                                <div class="flex flex-wrap items-center gap-2 text-xs">
                                    <span class="text-slate-600">Ready-made:</span>
                                    @foreach ($presets as $key => $preset)<button type="button" class="ds-btn ds-btn--secondary ds-btn--sm" data-preset="{{ $key }}">{{ $preset['label'] }}</button>@endforeach
                                    <button type="button" class="ds-btn ds-btn--ghost ds-btn--sm" data-preset="clear">Leave all as they are</button>
                                </div>
                                <div class="grid gap-3 sm:grid-cols-4">
                                    <label class="text-xs">Color<select name="printers[{{ $pid }}][settings][color]" class="mt-1 w-full rounded border-slate-300 text-sm" data-setting="color"><option value="">Leave as it is</option>@foreach ($labels['color'] as $val => $label)<option value="{{ $val }}" @selected($setting($pid, 'color') === $val)>{{ $label }}</option>@endforeach</select></label>
                                    <label class="text-xs">Two-sided<select name="printers[{{ $pid }}][settings][duplex]" class="mt-1 w-full rounded border-slate-300 text-sm" data-setting="duplex"><option value="">Leave as it is</option>@foreach ($labels['duplex'] as $val => $label)<option value="{{ $val }}" @selected($setting($pid, 'duplex') === $val)>{{ $label }}</option>@endforeach</select></label>
                                    <label class="text-xs">Paper size<select name="printers[{{ $pid }}][settings][paper_size]" class="mt-1 w-full rounded border-slate-300 text-sm" data-setting="paper_size"><option value="">Leave as it is</option>@foreach (PrintSettings::PAPER_LABELS as $val => $label)<option value="{{ $val }}" translate="no" @selected($setting($pid, 'paper_size') === $val)>{{ $label }}</option>@endforeach</select></label>
                                    <label class="text-xs">Orientation<select name="printers[{{ $pid }}][settings][orientation]" class="mt-1 w-full rounded border-slate-300 text-sm" data-setting="orientation"><option value="">Leave as it is</option>@foreach ($labels['orientation'] as $val => $label)<option value="{{ $val }}" @selected($setting($pid, 'orientation') === $val)>{{ $label }}</option>@endforeach</select></label>
                                    <label class="text-xs">Print quality<select name="printers[{{ $pid }}][settings][quality]" class="mt-1 w-full rounded border-slate-300 text-sm" data-setting="quality"><option value="">Leave as it is</option>@foreach ($labels['quality'] as $val => $label)<option value="{{ $val }}" @selected($setting($pid, 'quality') === $val)>{{ $label }}</option>@endforeach</select></label>
                                    <label class="text-xs">Pages per sheet<select name="printers[{{ $pid }}][settings][pages_per_sheet]" class="mt-1 w-full rounded border-slate-300 text-sm" data-setting="pages_per_sheet"><option value="">Leave as it is</option>@foreach (PrintSettings::PAGES_PER_SHEET as $n)<option value="{{ $n }}" @selected($setting($pid, 'pages_per_sheet') === (string) $n)>{{ $n }}</option>@endforeach</select></label>
                                    <label class="text-xs">Collate copies<select name="printers[{{ $pid }}][settings][collate]" class="mt-1 w-full rounded border-slate-300 text-sm" data-setting="collate"><option value="">Leave as it is</option><option value="1" @selected($setting($pid, 'collate') === '1')>On</option><option value="0" @selected($setting($pid, 'collate') === '0')>Off</option></select></label>
                                </div>
                                <details class="rounded-lg border border-slate-200 p-3" @if ($setting($pid, 'input_bin') !== '' || $setting($pid, 'media_type') !== '' || ($rows->get($pid)?->print_ticket_id) || ! empty($rows->get($pid)?->settings['vendor'])) open @endif>
                                    <summary class="cursor-pointer text-sm font-medium">Advanced: paper tray, paper type, vendor options, PrintTicket</summary>
                                    @if ($capture === null)
                                        <p class="mt-2 text-xs text-slate-600">Paper trays, paper types and the vendor's own options differ from printer to printer. Read them from a PC that has this printer (Tools, below), then they appear here.</p>
                                    @else
                                        <p class="mt-2 text-xs text-slate-600"><span>Options read from</span> <span translate="no">{{ $captureDeviceNames[$capture->device_id] ?? '' }}</span> <span>on</span> <span>{{ $capture->created_at?->format('Y-m-d H:i') }}</span>@if ($capture->status === 'pending') <span>(still waiting for the PC)</span>@endif.</p>
                                    @endif
                                    <div class="mt-2 grid gap-3 sm:grid-cols-2">
                                        <label class="text-xs">Paper tray<select name="printers[{{ $pid }}][settings][input_bin]" class="mt-1 w-full rounded border-slate-300 text-sm" data-setting="input_bin"><option value="">Leave as it is</option>@foreach ($bins as $o)<option value="{{ $o['ns'].'|'.$o['name'] }}" translate="no" @selected($setting($pid, 'input_bin') === $o['ns'].'|'.$o['name'])>{{ $o['display'] }}</option>@endforeach @if ($setting($pid, 'input_bin') !== '' && ! collect($bins)->contains(fn ($o) => $o['ns'].'|'.$o['name'] === $setting($pid, 'input_bin')))<option value="{{ $setting($pid, 'input_bin') }}" selected translate="no">{{ \Illuminate\Support\Str::after($setting($pid, 'input_bin'), '|') }}</option>@endif</select></label>
                                        <label class="text-xs">Paper type<select name="printers[{{ $pid }}][settings][media_type]" class="mt-1 w-full rounded border-slate-300 text-sm" data-setting="media_type"><option value="">Leave as it is</option>@foreach ($media as $o)<option value="{{ $o['ns'].'|'.$o['name'] }}" translate="no" @selected($setting($pid, 'media_type') === $o['ns'].'|'.$o['name'])>{{ $o['display'] }}</option>@endforeach @if ($setting($pid, 'media_type') !== '' && ! collect($media)->contains(fn ($o) => $o['ns'].'|'.$o['name'] === $setting($pid, 'media_type')))<option value="{{ $setting($pid, 'media_type') }}" selected translate="no">{{ \Illuminate\Support\Str::after($setting($pid, 'media_type'), '|') }}</option>@endif</select></label>
                                        @php
                                            // Stored vendor options whose feature the latest capture does not list are kept visible, so saving never drops them.
                                            $known = collect($vendor)->map(fn ($f) => $f['ns'].'|'.$f['name'])->all();
                                            foreach ((array) ($rows->get($pid)?->settings['vendor'] ?? []) as $pair) {
                                                $k = ($pair['feature']['ns'] ?? '').'|'.($pair['feature']['name'] ?? '');
                                                if (! in_array($k, $known, true)) {
                                                    $vendor[] = ['ns' => $pair['feature']['ns'] ?? '', 'name' => $pair['feature']['name'] ?? '', 'display' => $pair['feature']['name'] ?? '',
                                                        'options' => [['ns' => $pair['option']['ns'] ?? '', 'name' => $pair['option']['name'] ?? '', 'display' => $pair['option']['name'] ?? '']]];
                                                    $known[] = $k;
                                                }
                                            }
                                        @endphp
                                        @foreach (array_slice($vendor, 0, 40) as $vi => $feature)
                                            @php $fkey = $feature['ns'].'|'.$feature['name']; @endphp
                                            <label class="text-xs"><span translate="no">{{ $feature['display'] }}</span> <span class="text-slate-500">(vendor option)</span>
                                                <input type="hidden" name="printers[{{ $pid }}][settings][vendor][{{ $vi }}][feature]" value="{{ $fkey }}">
                                                <select name="printers[{{ $pid }}][settings][vendor][{{ $vi }}][option]" class="mt-1 w-full rounded border-slate-300 text-sm"><option value="">Leave as it is</option>@foreach ($feature['options'] as $o)<option value="{{ $o['ns'].'|'.$o['name'] }}" translate="no" @selected($vendorValue($pid, $vi, $fkey) === $o['ns'].'|'.$o['name'])>{{ $o['display'] }}</option>@endforeach</select></label>
                                        @endforeach
                                        <label class="text-xs sm:col-span-2">Start from a saved PrintTicket (optional; the choices above are applied on top)
                                            <select name="printers[{{ $pid }}][print_ticket_id]" class="mt-1 w-full rounded border-slate-300 text-sm">
                                                <option value="">None: start from the printer's own settings</option>
                                                @foreach ($tickets as $t)<option value="{{ $t->id }}" translate="no" @selected((string) old('printers.'.$pid.'.print_ticket_id', $rows->get($pid)?->print_ticket_id) === (string) $t->id)>{{ $t->name }}</option>@endforeach
                                            </select></label>
                                    </div>
                                </details>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        <section class="ds-card p-5" id="pk-default" data-profile-default>
            <h3 class="ds-card__title"><x-icon name="star" :size="16" /><span>Step 3.</span> <span>Default printer (optional)</span></h3>
            <p class="mt-1 text-sm text-slate-600">The printer that is chosen first when someone prints. It is set for each person when they sign in.</p>
            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                <label class="text-xs">Default printer
                    <select id="field-default_printer_id" name="default_printer_id" class="mt-1 w-full rounded {{ $bc('default_printer_id') }} text-sm" data-default-printer @error('default_printer_id') aria-invalid="true" @enderror>
                        <option value="">No default printer</option>
                        @foreach ($printers as $printer)<option value="{{ $printer->id }}" translate="no" data-for="{{ $printer->id }}" @selected((string) $v('default_printer_id') === (string) $printer->id)>{{ $printer->name }}</option>@endforeach
                    </select><x-printing.field-error name="default_printer_id" /></label>
                <fieldset id="field-default_printer_mode" class="text-sm">
                    <legend class="text-xs">How</legend>
                    {{-- A new profile and old input hold null (not an empty text) for "no default printer": both mean none. --}}
                    @php $mode = (string) $v('default_printer_mode', 'none'); $hasDefault = trim((string) $v('default_printer_id', '')) !== ''; @endphp
                    <label class="mt-1 flex items-center gap-2"><input type="radio" name="default_printer_mode" value="set_once" @checked($mode === 'set_once' || ($mode === 'none' && $hasDefault))> Set it once; people may choose another one</label>
                    <label class="mt-1 flex items-center gap-2"><input type="radio" name="default_printer_mode" value="always" @checked($mode === 'always')> Set it again at every sign-in</label>
                    <label class="mt-1 flex items-center gap-2"><input type="radio" name="default_printer_mode" value="none" @checked($mode === 'none' && ! $hasDefault)> Do not set a default printer</label>
                    <x-printing.field-error name="default_printer_mode" />
                </fieldset>
            </div>
        </section>

        <section id="field-papercut_mode" class="rounded-2xl border {{ $errors->hasAny(['papercut_mode', 'papercut_server']) ? 'border-rose-500' : 'border-slate-200' }} bg-white p-5 shadow-sm" data-profile-papercut>
            <h3 class="ds-card__title"><x-icon name="plug" :size="16" /><span>Step 4.</span> <span>PaperCut client (optional)</span></h3>
            <p class="mt-1 text-sm text-slate-600">Only if you use PaperCut. The client itself is installed from the PaperCut client page; here you choose which PaperCut server the PCs of this profile use.</p>
            @php $pc = (string) $v('papercut_mode', 'inherit'); $server = (array) ($profile->papercut_server ?? []); @endphp
            <div class="mt-3 grid gap-3 sm:grid-cols-3">
                <fieldset class="text-sm sm:col-span-3">
                    <label class="flex items-center gap-2"><input type="radio" name="papercut_mode" value="inherit" @checked($pc === 'inherit')> Use the organization's PaperCut setting</label>
                    <label class="mt-1 flex items-center gap-2"><input type="radio" name="papercut_mode" value="on" @checked($pc === 'on')> Use this PaperCut server</label>
                    <label class="mt-1 flex items-center gap-2"><input type="radio" name="papercut_mode" value="off" @checked($pc === 'off')> Take the DMS PaperCut settings off these PCs</label>
                </fieldset>
                <label class="text-xs sm:col-span-2">PaperCut server name or IPv4 address (empty: the organization's server)<input id="field-papercut_server" name="papercut_host" value="{{ old('papercut_host', ($server['server-name'] ?? '') !== '' ? $server['server-name'] : ($server['server-ip'] ?? '')) }}" maxlength="253" class="mt-1 w-full rounded {{ $bc('papercut_server') }} text-sm"><x-printing.field-error name="papercut_server" /><x-printing.field-error name="papercut_mode" /></label>
                <label class="text-xs">Port<input name="papercut_port" value="{{ old('papercut_port', $server['server-port'] ?? '9191') }}" inputmode="numeric" class="mt-1 w-full rounded {{ $bc('papercut_server') }} text-sm"></label>
            </div>
        </section>
        </fieldset>

        @if ($canEdit)
            <div class="flex flex-wrap gap-2">
                <x-ui.button variant="primary" type="submit" data-save>{{ $editing ? 'Save changes' : 'Save and choose who gets it' }}</x-ui.button>
                <x-ui.button variant="ghost" :href="route('admin.printing.profiles.index')">Back to print profiles</x-ui.button>
            </div>
        @endif
    </form>

    @if ($editing)
        <section class="ds-card p-5" id="pk-who" data-profile-assignments>
            <h3 class="ds-card__title"><x-icon name="users" :size="16" /><span>Step 5.</span> <span>Who gets this profile</span></h3>
            <p class="mt-1 text-sm text-slate-600" data-profile-reach>This profile reaches {{ $reach }} PC(s) now.</p>
            @foreach ($conflicts as $c)
                <p class="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-2 text-sm text-amber-950" data-profile-conflict>
                    <span>On {{ $c['count'] }} PC(s), the profile</span> <span translate="no">"{{ $c['winner'] }}"</span> <span>wins for</span> <span translate="no">{{ $c['subject'] }}</span><span>.</span>
                    <span>{{ $c['kind'] === 'settings' ? 'Its settings for this printer are used instead.' : ($c['kind'] === 'default_printer' ? 'Its default printer is used instead.' : 'Its PaperCut choice is used instead.') }}</span>
                    @if (($c['reason'] ?? '') === 'direct')
                        <span>That profile is given to the PC itself, and a profile given to a PC always wins over one given through a group, whatever the priority. Give this profile to those PCs themselves, or take the other one off them, to change that.</span>
                    @elseif (($c['reason'] ?? '') === 'name')
                        <span>Both have the same priority, so the name order decides. Raise the priority of this profile to change that.</span>
                    @else
                        <span>Raise the priority of this profile to change that.</span>
                    @endif
                </p>
            @endforeach
            <ul class="mt-3 space-y-1 text-sm">
                @forelse ($assignments as $a)
                    <li class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 px-3 py-2">
                        <span><span>{{ $a->target_type === 'group' ? 'Group' : 'PC' }}:</span> <span translate="no">{{ $targetNames[$a->target_type][$a->target_id] ?? $a->target_id }}</span></span>
                        @if ($can['deploy'])
                            <form method="post" action="{{ route('admin.printing.profiles.unassign', ['profileId' => $profile->id, 'assignmentId' => $a->id]) }}" onsubmit="return confirm('Stop giving this profile to these PCs?');">@csrf<button class="ds-btn ds-btn--secondary ds-btn--sm" type="submit">Remove</button></form>
                        @endif
                    </li>
                @empty
                    <li class="text-slate-600">Not given to any group or PC yet.</li>
                @endforelse
            </ul>
            @if ($can['deploy'])
                @if (count($allGroups) > 0)
                    <form method="post" action="{{ route('admin.printing.profiles.assign', ['profileId' => $profile->id]) }}" class="mt-3 grid gap-2 sm:grid-cols-4" data-assign-group>@csrf
                        <input type="hidden" name="target_type" value="group">
                        <label class="text-xs sm:col-span-2">Give it to a group<select name="target_id" class="mt-1 w-full rounded border-slate-300 text-sm" translate="no">@foreach ($allGroups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach</select></label>
                        <label class="text-xs">Your password (only for a group of more than {{ $bigReach }} PCs)<input type="password" name="admin_password" autocomplete="current-password" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                        <div class="flex items-end"><x-ui.button size="sm" type="submit">Give to group</x-ui.button></div>
                    </form>
                @else
                    <p class="mt-3 text-sm text-slate-600">No other groups. <a class="underline" href="{{ route('admin.groups') }}">Go to Groups</a></p>
                @endif
                @if (count($allDevices) > 0)
                    <form method="post" action="{{ route('admin.printing.profiles.assign', ['profileId' => $profile->id]) }}" class="mt-2 grid gap-2 sm:grid-cols-4" data-assign-device>@csrf
                        <input type="hidden" name="target_type" value="device">
                        <label class="text-xs sm:col-span-3">Give it to one PC<select name="target_id" class="mt-1 w-full rounded border-slate-300 text-sm" translate="no">@foreach ($allDevices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select></label>
                        <div class="flex items-end"><x-ui.button size="sm" type="submit">Give to PC</x-ui.button></div>
                    </form>
                @endif
            @endif
        </section>

        <section class="ds-card p-5" id="pk-report" data-profile-status>
            <h3 class="ds-card__title"><x-icon name="activity" :size="16" /><span>What the PCs report</span></h3>
            @if ($states->isEmpty())
                <p class="mt-2 text-sm text-slate-600">No PC has reported these printers yet.</p>
            @else
                <div class="mt-3 overflow-x-auto"><table class="min-w-full text-sm">
                    <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">PC</th><th class="py-2 pr-3">Printer</th><th class="py-2 pr-3">Printer state</th><th class="py-2 pr-3">Settings</th><th class="py-2 pr-3">Details</th></tr></thead>
                    <tbody>
                    @foreach ($states->take(300) as $s)
                        <tr class="border-t border-slate-100">
                            <td class="py-2 pr-3" translate="no">{{ $hostnames[$s->device_id] ?? $s->device_id }}</td>
                            <td class="py-2 pr-3" translate="no">{{ $s->local_name }}</td>
                            <td class="py-2 pr-3">{{ \App\Services\Printing\PrintStatusText::status((string) $s->status) }}</td>
                            <td class="py-2 pr-3">{{ \App\Services\Printing\PrintStatusText::settings($s->settings_status) }}</td>
                            <td class="py-2 pr-3 text-slate-600">@if ($s->settings_message)<x-printing.settings-message :message="$s->settings_message" />@else{{ \App\Services\Printing\PrintStatusText::message($s->message) }}@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </section>
    @endif

    @if ($canEdit)
        <section class="ds-card p-5" id="pk-tools" data-profile-tools>
            <h3 class="ds-card__title"><x-icon name="wrench" :size="16" /><span>Tools</span></h3>
            <div class="mt-3 grid gap-5 lg:grid-cols-2">
                <div data-capture>
                    <h4 class="text-sm font-semibold">Read a printer's options from a PC</h4>
                    <p class="mt-1 text-xs text-slate-600">The PC reads the trays, paper types and vendor options of one printer and its current settings. Nothing on the PC changes. The printer must already be installed on that PC.</p>
                    <form method="post" action="{{ route('admin.printing.profiles.capture') }}" class="mt-2 grid gap-2 sm:grid-cols-2">@csrf
                        <label class="text-xs">PC<select name="device_id" class="mt-1 w-full rounded border-slate-300 text-sm" translate="no" data-capture-device>@foreach ($captureDevices as $d)<option value="{{ $d['id'] }}">{{ $d['hostname'] }}</option>@endforeach</select></label>
                        <label class="text-xs">Printer on that PC<input name="printer_name" list="capture-printer-names" required maxlength="200" class="mt-1 w-full rounded border-slate-300 text-sm" data-capture-printer></label>
                        <datalist id="capture-printer-names"></datalist>
                        <div class="sm:col-span-2"><x-ui.button size="sm" type="submit">Read options</x-ui.button></div>
                    </form>
                    @if ($recentCaptures->isNotEmpty())
                        <ul class="mt-3 space-y-1 text-xs text-slate-600">
                            @foreach ($recentCaptures as $c)
                                <li><span translate="no">{{ $c->printer_name }}</span> <span>on</span> <span translate="no">{{ $captureDeviceNames[$c->device_id] ?? '' }}</span>: <span>{{ $c->status === 'done' ? 'read' : ($c->status === 'pending' ? 'waiting for the PC' : 'failed') }}</span>@if ($c->message) <span>({{ $c->message }})</span>@endif</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                <div data-ticket-upload>
                    <h4 class="text-sm font-semibold">Upload a PrintTicket</h4>
                    <p class="mt-1 text-xs text-slate-600">A PrintTicket is a Windows file with every setting of a printer, also the vendor's own. Make one in PowerShell on a PC where the printer is set up the way you want:</p>
                    <p class="mt-1"><code class="text-xs">(Get-PrintConfiguration -PrinterName 'Lab 1').PrintTicketXML | Out-File ticket.xml</code></p>
                    <p class="mt-1 text-xs text-slate-600">Or use "Read options" above: it keeps the PC's current settings as a PrintTicket too.</p>
                    <form method="post" action="{{ route('admin.printing.profiles.tickets.upload') }}" enctype="multipart/form-data" class="mt-2 grid gap-2 sm:grid-cols-2">@csrf
                        <label class="text-xs">Name (optional)<input name="ticket_name" value="{{ old('ticket_name') }}" maxlength="80" class="mt-1 w-full rounded {{ $bc('ticket_name') }} text-sm"><x-printing.field-error name="ticket_name" /></label>
                        <label class="text-xs">PrintTicket file (.xml, at most 256 KB)<input type="file" name="ticket" accept=".xml,text/xml,application/xml" required class="mt-1 block rounded border {{ $bc('ticket') }} text-sm"><x-printing.field-error name="ticket" /></label>
                        <div class="sm:col-span-2"><x-ui.button size="sm" type="submit">Upload</x-ui.button></div>
                    </form>
                </div>
            </div>
        </section>

        @if ($editing)
            <section class="ds-card p-5" style="border-color: var(--ds-danger-bd)">
                <h3 class="ds-card__title"><x-icon name="trash-2" :size="16" /><span>Share or remove</span></h3>
                <div class="mt-3 flex flex-wrap items-end gap-2">
                    <x-ui.button size="sm" :href="route('admin.printing.profiles.export', ['profileId' => $profile->id])">Export to a file</x-ui.button>
                    <form method="post" action="{{ route('admin.printing.profiles.duplicate', ['profileId' => $profile->id]) }}">@csrf<x-ui.button size="sm" type="submit">Make a copy</x-ui.button></form>
                    <form method="post" action="{{ route('admin.printing.profiles.delete', ['profileId' => $profile->id]) }}" class="flex flex-wrap items-end gap-2" onsubmit="return confirm('Delete this print profile? The PCs lose what only this profile gave them.');">@csrf
                        @if ($reach > $bigReach)<label class="text-xs">Your password<input type="password" name="admin_password" autocomplete="current-password" class="mt-1 w-full rounded border-slate-300 text-sm"></label>@endif
                        <x-ui.button size="sm" variant="danger" type="submit" icon="trash-2">Delete profile</x-ui.button>
                    </form>
                </div>
            </section>
        @endif
    @endif

    <script type="application/json" id="print-profile-presets">@json($presetsJson, JSON_HEX_TAG | JSON_HEX_AMP)</script>
    <script type="application/json" id="print-profile-capture-printers">@json(collect($captureDevices)->mapWithKeys(fn ($d) => [$d['id'] => $d['printers']]), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES)</script>
    <script>
        (function () {
            var form = document.querySelector('[data-profile-form]');
            if (form) {
                var presets = JSON.parse(document.getElementById('print-profile-presets').textContent || '{}');
                var defaultSelect = form.querySelector('[data-default-printer]');
                function sync() {
                    form.querySelectorAll('[data-printer-card]').forEach(function (card) {
                        var on = card.querySelector('[data-include]').checked;
                        card.querySelector('[data-settings]').classList.toggle('hidden', !on);
                        var opt = defaultSelect ? defaultSelect.querySelector('[data-for="' + card.getAttribute('data-printer-card') + '"]') : null;
                        if (opt) { opt.disabled = !on; if (!on && opt.selected) { defaultSelect.value = ''; } }
                    });
                }
                form.addEventListener('change', sync);
                form.querySelectorAll('[data-preset]').forEach(function (button) {
                    button.addEventListener('click', function () {
                        var card = button.closest('[data-printer-card]');
                        var values = button.getAttribute('data-preset') === 'clear' ? {} : (presets[button.getAttribute('data-preset')] || {});
                        card.querySelectorAll('[data-setting]').forEach(function (select) {
                            var key = select.getAttribute('data-setting');
                            var value = Object.prototype.hasOwnProperty.call(values, key) ? String(values[key] === true ? '1' : (values[key] === false ? '0' : values[key])) : '';
                            select.value = value;
                        });
                    });
                });
                sync();
            }
            // The entries of the error summary at the top lead to their field: scroll there and put the cursor in it.
            document.querySelectorAll('[data-error-link]').forEach(function (link) {
                link.addEventListener('click', function (event) {
                    var target = document.getElementById((link.getAttribute('href') || '').replace('#', ''));
                    if (!target) { return; }
                    event.preventDefault();
                    target.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    var focusable = target.matches('input,select,textarea') ? target : target.querySelector('input,select,textarea');
                    if (focusable) { focusable.focus({ preventScroll: true }); }
                });
            });
            var deviceSelect = document.querySelector('[data-capture-device]');
            var list = document.getElementById('capture-printer-names');
            if (deviceSelect && list) {
                var names = JSON.parse(document.getElementById('print-profile-capture-printers').textContent || '{}');
                function fillNames() {
                    list.innerHTML = '';
                    (names[deviceSelect.value] || []).forEach(function (n) { var o = document.createElement('option'); o.value = n; list.appendChild(o); });
                }
                deviceSelect.addEventListener('change', fillNames);
                fillNames();
            }
        })();
    </script>
</x-printing.page>
