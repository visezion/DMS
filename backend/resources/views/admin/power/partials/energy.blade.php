{{-- Energy: the estimate on the left, its three settings on the right, a small picture at the far right on wide screens. --}}
<section class="pw-energy" data-power-energy>
    <div @class(['pw-energy__grid', 'has-form' => $can['manage']])>
        <div class="min-w-0">
            <div class="flex items-start gap-4">
                <span class="pw-energy__icon"><x-icon name="leaf" :size="30" /></span>
                <div class="min-w-0">
                    <h2 class="text-base font-semibold" style="color: var(--ds-text)">Estimated energy saved (last 30 days)</h2>
                    <p class="pw-energy__value"><span translate="no">{{ number_format($energy['kwh'], 1) }}</span> <span class="pw-energy__unit">kWh</span></p>
                    @if ($energy['cost'] !== null)<p class="text-sm font-medium" style="color: var(--ds-text-2)" translate="no">&asymp; {{ number_format($energy['cost'], 2) }} {{ $energy['currency'] }}</p>@endif
                </div>
            </div>
            <p class="mt-3 text-xs leading-relaxed" style="color: var(--ds-text-2)" data-power-energy-note>This is an estimate, not a measurement. DMS counts the hours each PC was off after a shutdown that the PC confirmed (until the next scheduled wake-up, until it was seen online again, or at most 24 hours) and multiplies them by <span translate="no">{{ $energy['watts'] }}</span> <span>watts per PC, which is your own assumption.</span>@if ($energy['cost'] === null) <span>Set a price per kWh below to see a cost.</span>@endif</p>
            <p class="pw-energy__facts">
                <x-icon name="info" :size="16" />
                <span><span translate="no">{{ $energy['shutdowns'] }}</span> <span>confirmed shutdowns</span>, <span translate="no">{{ $energy['pc_hours'] }}</span> <span>PC hours off.</span></span>
            </p>
        </div>

        @if ($can['manage'])
            <form method="post" action="{{ route('admin.power.settings') }}" class="pw-energy__form" data-power-settings>@csrf
                <div class="grid gap-3 sm:grid-cols-3">
                    <label class="block min-w-0">
                        <span class="pw-field__label">Watts per PC</span>
                        <span class="pw-field"><x-icon name="zap" :size="16" /><input type="number" name="watts_per_pc" min="1" max="2000" value="{{ old('watts_per_pc', $settings['watts']) }}" class="ds-input"></span>
                        @error('watts_per_pc')<span class="mt-1 block text-xs" style="color: var(--ds-danger-fg)">{{ $message }}</span>@enderror
                    </label>
                    <label class="block min-w-0">
                        <span class="pw-field__label">Price per kWh (optional)</span>
                        <span class="pw-field"><x-icon name="coins" :size="16" /><input type="number" step="0.0001" min="0" name="price_per_kwh" value="{{ old('price_per_kwh', $settings['price']) }}" class="ds-input"></span>
                        @error('price_per_kwh')<span class="mt-1 block text-xs" style="color: var(--ds-danger-fg)">{{ $message }}</span>@enderror
                    </label>
                    <label class="block min-w-0">
                        <span class="pw-field__label">Currency label (optional)</span>
                        <span class="pw-field"><x-icon name="tag" :size="16" /><input type="text" name="currency" maxlength="12" value="{{ old('currency', $settings['currency']) }}" class="ds-input"></span>
                        @error('currency')<span class="mt-1 block text-xs" style="color: var(--ds-danger-fg)">{{ $message }}</span>@enderror
                    </label>
                </div>
                <div class="mt-3"><x-ui.button variant="primary" type="submit" icon="save">Save</x-ui.button></div>
            </form>
        @endif

        {{-- A laptop with a power sign and a small plant: decoration only. --}}
        <svg class="pw-energy__art" viewBox="0 0 260 170" aria-hidden="true" focusable="false">
            <defs>
                <linearGradient id="pw-screen" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#3b82f6" /><stop offset="1" stop-color="#1d4ed8" /></linearGradient>
                <linearGradient id="pw-leaf" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#4ade80" /><stop offset="1" stop-color="#16a34a" /></linearGradient>
            </defs>
            <ellipse cx="128" cy="152" rx="110" ry="10" fill="#1e3a8a" opacity=".08" />
            <path d="M58 30 a8 8 0 0 1 8-8 h118 a8 8 0 0 1 8 8 v88 H58z" fill="#1e293b" />
            <rect x="65" y="29" width="120" height="83" rx="4" fill="url(#pw-screen)" />
            <path d="M40 120 h170 l-12 18 a6 6 0 0 1-5 3 H57 a6 6 0 0 1-5-3z" fill="#cbd5e1" />
            <path d="M40 120 h170 v3 H40z" fill="#94a3b8" />
            <path d="M113 59 a18 18 0 1 0 24 0" fill="none" stroke="#fff" stroke-width="6" stroke-linecap="round" />
            <path d="M125 50 v20" stroke="#fff" stroke-width="6" stroke-linecap="round" />
            <path d="M221 146 c-2-22 2-44 14-64" fill="none" stroke="#15803d" stroke-width="3" stroke-linecap="round" />
            <path d="M233 88 c-18-10-22-30-14-44 c14 6 20 26 14 44z" fill="url(#pw-leaf)" />
            <path d="M236 96 c14-14 30-14 40-6 c-10 12-26 14-40 6z" fill="url(#pw-leaf)" transform="translate(-20 0)" />
            <path d="M225 120 c-16-4-26-16-26-30 c14 2 24 14 26 30z" fill="url(#pw-leaf)" />
            <path d="M210 146 h26 l-3 14 h-20z" fill="#e2e8f0" />
        </svg>
    </div>
</section>
