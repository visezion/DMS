<x-admin-layout title="Branding" heading="Branding">
    @php
        $branding = array_merge([
            'project_name' => 'DMS',
            'project_tagline' => 'Centralized control for Windows fleet operations',
            'primary_color' => '#0EA5E9',
            'accent_color' => '#F97316',
            'background_color' => '#F1F5F9',
            'sidebar_tint' => '#FFFFFF',
            'border_radius_px' => 12,
            'logo_url' => null,
            'favicon_url' => null,
        ], is_array($branding ?? null) ? $branding : []);
        $wallNow = in_array($branding['wallpaper'] ?? null, \App\Support\Branding::WALLPAPERS, true) ? $branding['wallpaper'] : \App\Support\Branding::DEFAULT_WALLPAPER;
        $wallPicture = is_string($branding['wallpaper_url'] ?? null) && str_starts_with($branding['wallpaper_url'], '/uploads/') ? $branding['wallpaper_url'] : '';
        if ($wallNow === 'custom' && $wallPicture === '') { $wallNow = \App\Support\Branding::DEFAULT_WALLPAPER; }
        $wallChoice = old('wallpaper', $wallNow);
        $dockNow = old('dock_mode', in_array($branding['dock_mode'] ?? null, \App\Support\Branding::DOCK_MODES, true) ? $branding['dock_mode'] : \App\Support\Branding::DEFAULT_DOCK_MODE);
        $menuNow = old('menu_mode', in_array($branding['menu_mode'] ?? null, \App\Support\Branding::MENU_MODES, true) ? $branding['menu_mode'] : \App\Support\Branding::DEFAULT_MENU_MODE);
    @endphp

    {{-- Modern view: the header and hero below give way to the design studio stage inside the form (data-brand-classic). --}}
    <div data-brand-classic>
    <x-ui.page-header title="Branding" description="Name, logo and colors" help="One identity for the whole product: console, sign-in, setup, public forms, error pages, e-mails and printed labels. Until a project name is set here, the organization name (or DMS) is used. Text and buttons always get a readable variant of the primary color, so low-contrast colors never break readability." icon="palette">
        <x-ui.button variant="secondary" icon="arrow-left" :href="route('admin.settings')">Back to Settings</x-ui.button>
    </x-ui.page-header>

    <x-ui.hero tone="accent" icon="palette" eyebrow="Current identity" :title="$branding['project_name']" :text="$branding['project_tagline']" dataTitle>
        <div class="flex flex-wrap items-center gap-2" data-brand-swatches>
            @foreach (['primary_color' => 'Primary Color', 'accent_color' => 'Accent Color', 'background_color' => 'Background Color', 'sidebar_tint' => 'Sidebar Tint'] as $swatch => $swatchLabel)
                <span class="ds-chip"><span class="inline-block h-3.5 w-3.5 rounded-full border border-slate-300" style="background: {{ $branding[$swatch] }}" data-swatch="{{ $swatch }}"></span><span>{{ $swatchLabel }}</span> <span class="font-mono text-xs" translate="no">{{ $branding[$swatch] }}</span></span>
            @endforeach
        </div>
    </x-ui.hero>
    </div>

    <form method="POST" action="{{ route('admin.settings.branding.update') }}" enctype="multipart/form-data" class="grid gap-4 lg:grid-cols-3 lg:items-start" data-brand-form>
        @csrf
        @include('partials.modern-desk.branding')
        <div class="grid gap-4 lg:col-span-2" data-brand-controls>
            <x-ui.card data-brand-card="brand" title="Brand Settings" icon="sparkles" description="The name and logo people see everywhere.">
                <div class="grid gap-4 md:grid-cols-2">
                    <div>
                        <label class="ds-label" for="brand-project_name">Project Name</label>
                        <input id="brand-project_name" name="project_name" value="{{ old('project_name', $branding['project_name']) }}" class="ds-input mt-1 w-full @error('project_name') is-invalid @enderror" /><x-ui.field-error name="project_name" />
                    </div>
                    <div>
                        <label class="ds-label" for="brand-project_tagline">Project Tagline</label>
                        <input id="brand-project_tagline" name="project_tagline" value="{{ old('project_tagline', $branding['project_tagline']) }}" class="ds-input mt-1 w-full @error('project_tagline') is-invalid @enderror" /><x-ui.field-error name="project_tagline" />
                    </div>
                    <div>
                        <label class="ds-label" for="brand-logo">Project Logo</label>
                        <input id="brand-logo" type="file" name="logo" accept="image/*" class="ds-input mt-1 w-full text-xs @error('logo') is-invalid @enderror" /><x-ui.field-error name="logo" />
                        <label class="mt-2 inline-flex items-center gap-2 text-xs text-slate-700">
                            <input type="checkbox" name="remove_logo" value="1" class="rounded border-slate-300">
                            Remove current logo
                        </label>
                    </div>
                    <div>
                        <label class="ds-label" for="brand-favicon">Favicon</label>
                        <input id="brand-favicon" type="file" name="favicon" accept="image/*" class="ds-input mt-1 w-full text-xs @error('favicon') is-invalid @enderror" /><x-ui.field-error name="favicon" />
                        <label class="mt-2 inline-flex items-center gap-2 text-xs text-slate-700">
                            <input type="checkbox" name="remove_favicon" value="1" class="rounded border-slate-300">
                            Remove current favicon
                        </label>
                    </div>
                </div>
            </x-ui.card>

            <x-ui.card data-brand-card="colors" title="Colors and shape" icon="palette" description="Text and buttons always get a readable variant of the primary color.">
                <div class="grid gap-4 md:grid-cols-2">
                    <div>
                        <label class="ds-label" for="brand-primary_color">Primary Color</label>
                        <div class="mt-1 flex items-center gap-2">
                            <input type="color" value="{{ $branding['primary_color'] }}" data-target="primary_color" aria-label="Primary Color" class="brand-color-picker h-10 w-14 shrink-0 rounded border border-slate-300 p-1" />
                            <input id="brand-primary_color" name="primary_color" value="{{ old('primary_color', $branding['primary_color']) }}" class="ds-input w-full font-mono text-xs uppercase @error('primary_color') is-invalid @enderror" />
                        </div><x-ui.field-error name="primary_color" />
                    </div>
                    <div>
                        <label class="ds-label" for="brand-accent_color">Accent Color</label>
                        <div class="mt-1 flex items-center gap-2">
                            <input type="color" value="{{ $branding['accent_color'] }}" data-target="accent_color" aria-label="Accent Color" class="brand-color-picker h-10 w-14 shrink-0 rounded border border-slate-300 p-1" />
                            <input id="brand-accent_color" name="accent_color" value="{{ old('accent_color', $branding['accent_color']) }}" class="ds-input w-full font-mono text-xs uppercase @error('accent_color') is-invalid @enderror" />
                        </div><x-ui.field-error name="accent_color" />
                    </div>
                    <div>
                        <label class="ds-label" for="brand-background_color">Background Color</label>
                        <div class="mt-1 flex items-center gap-2">
                            <input type="color" value="{{ $branding['background_color'] }}" data-target="background_color" aria-label="Background Color" class="brand-color-picker h-10 w-14 shrink-0 rounded border border-slate-300 p-1" />
                            <input id="brand-background_color" name="background_color" value="{{ old('background_color', $branding['background_color']) }}" class="ds-input w-full font-mono text-xs uppercase @error('background_color') is-invalid @enderror" />
                        </div><x-ui.field-error name="background_color" />
                    </div>
                    <div>
                        <label class="ds-label" for="brand-sidebar_tint">Sidebar Tint</label>
                        <div class="mt-1 flex items-center gap-2">
                            <input type="color" value="{{ $branding['sidebar_tint'] }}" data-target="sidebar_tint" aria-label="Sidebar Tint" class="brand-color-picker h-10 w-14 shrink-0 rounded border border-slate-300 p-1" />
                            <input id="brand-sidebar_tint" name="sidebar_tint" value="{{ old('sidebar_tint', $branding['sidebar_tint']) }}" class="ds-input w-full font-mono text-xs uppercase @error('sidebar_tint') is-invalid @enderror" />
                        </div><x-ui.field-error name="sidebar_tint" />
                    </div>
                    <div>
                        <label class="ds-label" for="brand-border_radius_px">Global Border Radius (px)</label>
                        <input id="brand-border_radius_px" type="number" min="0" max="32" name="border_radius_px" value="{{ old('border_radius_px', (int) ($branding['border_radius_px'] ?? 12)) }}" class="ds-input mt-1 w-full @error('border_radius_px') is-invalid @enderror" /><x-ui.field-error name="border_radius_px" />
                        <p class="ds-help">Applies to cards, forms, buttons, and panels across admin pages.</p>
                    </div>
                </div>
            </x-ui.card>

            <x-ui.card id="wallpaper" title="Wallpaper" icon="image" description="One wallpaper for everyone: the modern view and the sign-in page.">
                <div class="brand-walls" role="radiogroup" aria-label="{{ \App\Support\Admin\UiText::t('Wallpaper') }}" data-brand-walls>
                    @foreach (['painting' => 'Painting', 'warm' => 'Golden hour', 'lake' => 'Night lake', 'custom' => 'Your picture'] as $wallKey => $wallLabel)
                        <label class="brand-wall" data-brand-wall="{{ $wallKey }}">
                            <input type="radio" name="wallpaper" value="{{ $wallKey }}" class="sr-only" @checked($wallChoice === $wallKey) @disabled($wallKey === 'custom' && $wallPicture === '') />
                            <span class="brand-wall__view brand-wall__view--{{ $wallKey }}" @if ($wallKey === 'custom' && $wallPicture !== '') style="background-image: url('{{ $wallPicture }}')" @endif>
                                @if ($wallKey === 'custom' && $wallPicture === '')
                                    <span class="brand-wall__empty"><x-icon name="upload" :size="18" /> <span>Upload below</span></span>
                                @endif
                                <span class="brand-wall__tick" aria-hidden="true"><x-icon name="check" :size="14" /></span>
                            </span>
                            <span class="brand-wall__name">{{ $wallLabel }}</span>
                        </label>
                    @endforeach
                </div>
                <div class="mt-4 grid gap-3 md:grid-cols-2">
                    <div>
                        <label class="ds-label" for="brand-wallpaper_file">Upload a picture</label>
                        <input id="brand-wallpaper_file" type="file" name="wallpaper_file" accept="image/png,image/jpeg,image/webp" class="ds-input mt-1 w-full text-xs @error('wallpaper_file') is-invalid @enderror" data-brand-wall-file /><x-ui.field-error name="wallpaper_file" />
                        <p class="ds-help">PNG, JPEG or WebP, at most 25 MB. It is kept exactly as uploaded and shown whole, never enlarged.</p>
                    </div>
                    @if ($wallPicture !== '')
                        <div class="flex items-end">
                            <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                                <input type="checkbox" name="remove_wallpaper" value="1" class="rounded border-slate-300">
                                Remove the uploaded picture (the painting comes back)
                            </label>
                        </div>
                    @endif
                </div>
            </x-ui.card>

            <x-ui.card id="menus" title="Menus" icon="panel-left" description="How the menus of the modern view open, for everyone. On phones and tablets the menu stays a drawer.">
                <fieldset>
                    <legend class="ds-label">Menu (the dock of app icons)</legend>
                    <div class="brand-modes mt-2">
                        @foreach (['icons' => ['Icons only', 'Never opens; the name shows beside an icon you point at.'], 'hover' => ['Open on hover', 'Opens with the names while you point at it.']] as $modeKey => [$modeLabel, $modeHelp])
                            <label class="brand-mode">
                                <input type="radio" name="dock_mode" value="{{ $modeKey }}" class="sr-only" @checked($dockNow === $modeKey) />
                                <span class="brand-mode__view" aria-hidden="true">
                                    <span class="brand-mode__dock brand-mode__dock--{{ $modeKey }}"><i></i><i></i><i></i><i></i></span>
                                </span>
                                <span class="brand-mode__name">{{ $modeLabel }}</span>
                                <span class="brand-mode__help">{{ $modeHelp }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
                <fieldset class="mt-5">
                    <legend class="ds-label">Submenu (the pages of the open app)</legend>
                    <div class="brand-modes mt-2">
                        @foreach (['open' => ['Always open', 'Names, counts and sub-pages are always shown.'], 'icons' => ['Icons only', 'A slim column of icons; the name shows beside an icon you point at.'], 'hover' => ['Open on hover', 'A slim column of icons that opens while you point at it.']] as $modeKey => [$modeLabel, $modeHelp])
                            <label class="brand-mode">
                                <input type="radio" name="menu_mode" value="{{ $modeKey }}" class="sr-only" @checked($menuNow === $modeKey) />
                                <span class="brand-mode__view" aria-hidden="true">
                                    <span class="brand-mode__dock brand-mode__dock--icons"><i></i><i></i><i></i><i></i></span>
                                    <span class="brand-mode__card brand-mode__card--{{ $modeKey }}"><b></b><b></b><b></b></span>
                                </span>
                                <span class="brand-mode__name">{{ $modeLabel }}</span>
                                <span class="brand-mode__help">{{ $modeHelp }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            </x-ui.card>

            <div class="flex flex-wrap items-center gap-3" data-brand-save>
                <x-ui.button variant="primary" type="submit" icon="save">Save Branding</x-ui.button>
                <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="reset_defaults" value="1" class="rounded border-slate-300">
                    Reset to default look
                </label>
            </div>
        </div>

        <x-ui.card data-brand-assets title="Current Assets" icon="layers">
            <div class="space-y-4 text-sm">
                <div>
                    <p class="ds-label">Logo</p>
                    @if(!empty($branding['logo_url']))
                        <img src="{{ $branding['logo_url'] }}" alt="Current logo" class="mt-2 max-h-20 rounded border border-slate-200 bg-slate-50 p-2" />
                    @else
                        <p class="mt-2 text-xs text-slate-500">No logo uploaded.</p>
                    @endif
                </div>
                <div>
                    <p class="ds-label">Favicon</p>
                    @if(!empty($branding['favicon_url']))
                        <img src="{{ $branding['favicon_url'] }}" alt="Current favicon" class="mt-2 h-10 w-10 rounded border border-slate-200 bg-slate-50 p-1" />
                    @else
                        <p class="mt-2 text-xs text-slate-500">No favicon uploaded.</p>
                    @endif
                </div>
            </div>
        </x-ui.card>
    </form>

    <style>
        [data-brand-classic] { display: contents; }
        .brand-walls { display: grid; gap: .85rem; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); }
        .brand-wall { display: grid; gap: .45rem; cursor: pointer; }
        .brand-wall:has(input:disabled) { cursor: default; }
        .brand-wall__view { position: relative; display: grid; place-items: center; aspect-ratio: 16 / 10; border-radius: .85rem; border: 2px solid var(--ds-border); background: #2a2118 center / cover no-repeat; overflow: hidden; transition: transform .2s, border-color .2s, box-shadow .2s; }
        .brand-wall:hover .brand-wall__view { transform: translateY(-2px); }
        .brand-wall input:checked + .brand-wall__view { border-color: var(--ds-accent); box-shadow: 0 0 0 3px var(--ds-accent-soft); }
        .brand-wall input:focus-visible + .brand-wall__view { outline: 2px solid var(--ds-accent); outline-offset: 2px; }
        .brand-wall__view--painting { background-image: url('{{ asset('images/wallpapers/painting-cole-consummation.jpg') }}'); }
        .brand-wall__view--warm { background: radial-gradient(ellipse 40% 50% at 50% 25%, rgba(246, 236, 214, .95), rgba(246, 236, 214, 0) 70%), radial-gradient(ellipse 30% 40% at 30% 65%, rgba(170, 52, 40, .9), rgba(170, 52, 40, 0) 70%), radial-gradient(ellipse 30% 40% at 68% 66%, rgba(60, 96, 150, .9), rgba(60, 96, 150, 0) 70%), linear-gradient(180deg, #7a6243 0%, #9a7a50 35%, #6e5134 70%, #3e2d1e 100%); }
        .brand-wall__view--lake { background: radial-gradient(ellipse 50% 18% at 30% 22%, rgba(34, 211, 238, .35), rgba(34, 211, 238, 0) 70%), radial-gradient(ellipse 80% 20% at 52% 70%, rgba(255, 176, 122, .5), rgba(255, 176, 122, 0) 70%), linear-gradient(180deg, #040915 0%, #16244a 38%, #4a3263 55%, #b8645a 64%, #e59a6a 70%, #1b2440 72%, #050b18 100%); }
        .brand-wall__view--custom { background-color: var(--ds-surface-2); }
        .brand-wall__empty { display: inline-flex; align-items: center; gap: .4rem; font-size: .8rem; color: var(--ds-text-2); }
        .brand-wall__tick { position: absolute; top: .45rem; right: .45rem; display: none; place-items: center; width: 1.5rem; height: 1.5rem; border-radius: 50%; color: #fff; background: var(--ds-accent-strong); }
        .brand-wall input:checked + .brand-wall__view .brand-wall__tick { display: grid; }
        .brand-wall__name { font-size: .875rem; font-weight: 600; color: var(--ds-text); }

        .brand-modes { display: grid; gap: .85rem; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); }
        .brand-mode { display: grid; gap: .3rem; align-content: start; cursor: pointer; }
        .brand-mode__view { position: relative; display: flex; gap: 6px; align-items: stretch; height: 86px; padding: 8px; border-radius: .85rem; border: 2px solid var(--ds-border); background: linear-gradient(160deg, #6b5a44, #2f261c); transition: transform .2s, border-color .2s, box-shadow .2s; }
        .brand-mode:hover .brand-mode__view { transform: translateY(-2px); }
        .brand-mode input:checked + .brand-mode__view { border-color: var(--ds-accent); box-shadow: 0 0 0 3px var(--ds-accent-soft); }
        .brand-mode input:focus-visible + .brand-mode__view { outline: 2px solid var(--ds-accent); outline-offset: 2px; }
        .brand-mode__dock { display: grid; align-content: start; gap: 5px; width: 18px; padding: 4px 3px; border-radius: 7px; background: rgba(255, 255, 255, .28); }
        .brand-mode__dock i { display: block; height: 9px; border-radius: 3px; background: rgba(255, 255, 255, .9); }
        .brand-mode__dock--hover { width: 62px; }
        .brand-mode__dock--hover i { width: 100%; background: linear-gradient(90deg, #fff 0 10px, rgba(255, 255, 255, .45) 10px); }
        .brand-mode__card { display: grid; align-content: start; gap: 5px; width: 66px; padding: 5px 4px; border-radius: 7px; background: rgba(255, 255, 255, .22); }
        .brand-mode__card b { display: block; height: 8px; border-radius: 3px; background: linear-gradient(90deg, #fff 0 9px, rgba(255, 255, 255, .45) 9px); }
        .brand-mode__card--icons { width: 18px; }
        .brand-mode__card--icons b { background: #fff; }
        .brand-mode__card--hover { width: 18px; position: relative; }
        .brand-mode__card--hover b { background: #fff; }
        .brand-mode__card--hover::after { content: ""; position: absolute; left: 100%; top: 6px; width: 46px; height: 32px; border-radius: 0 7px 7px 0; background: repeating-linear-gradient(180deg, rgba(255, 255, 255, .45) 0 8px, transparent 8px 13px); opacity: .8; }
        .brand-mode__name { font-size: .875rem; font-weight: 600; color: var(--ds-text); }
        .brand-mode__help { font-size: .78rem; color: var(--ds-text-2); line-height: 1.35; }
    </style>
    <script>
        (function () {
            // Choosing a picture to upload selects "Your picture" and shows it at once.
            const file = document.querySelector('[data-brand-wall-file]');
            const custom = document.querySelector('[data-brand-wall="custom"]');
            if (file && custom) {
                file.addEventListener('change', function () {
                    const chosen = file.files && file.files[0];
                    if (!chosen || !/^image\/(png|jpeg|webp)$/.test(chosen.type)) return;
                    const radio = custom.querySelector('input');
                    const view = custom.querySelector('.brand-wall__view');
                    const empty = custom.querySelector('.brand-wall__empty');
                    radio.disabled = false; radio.checked = true;
                    view.style.backgroundImage = 'url("' + URL.createObjectURL(chosen) + '")';
                    if (empty) empty.remove();
                });
            }
            document.querySelectorAll('.brand-color-picker').forEach(function (picker) {
                picker.addEventListener('input', function () {
                    const target = picker.getAttribute('data-target');
                    if (!target) return;
                    const input = document.querySelector(`input[name="${target}"]`);
                    if (!input) return;
                    input.value = String(picker.value || '').toUpperCase();
                });
            });
        })();
    </script>
</x-admin-layout>
