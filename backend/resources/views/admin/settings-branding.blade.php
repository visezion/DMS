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
    @endphp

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

    <form method="POST" action="{{ route('admin.settings.branding.update') }}" enctype="multipart/form-data" class="grid gap-4 lg:grid-cols-3 lg:items-start">
        @csrf
        <div class="grid gap-4 lg:col-span-2">
            <x-ui.card title="Brand Settings" icon="sparkles" description="The name and logo people see everywhere.">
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

            <x-ui.card title="Colors and shape" icon="palette" description="Text and buttons always get a readable variant of the primary color.">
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

            <div class="flex flex-wrap items-center gap-3">
                <x-ui.button variant="primary" type="submit" icon="save">Save Branding</x-ui.button>
                <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="reset_defaults" value="1" class="rounded border-slate-300">
                    Reset to default look
                </label>
            </div>
        </div>

        <x-ui.card title="Current Assets" icon="layers">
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

    <script>
        (function () {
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
