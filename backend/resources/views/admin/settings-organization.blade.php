<x-admin-layout title="Organization" heading="Organization">
    @php
        $input = 'ds-input mt-1 w-full';
        $label = 'ds-label';
        $filledName = trim((string) ($values['org_name'] ?? '')) !== '';
        $presets = ['preset_dns_primary' => 'Preferred DNS server', 'preset_dns_secondary' => 'Alternate DNS server', 'preset_address' => 'Example IPv4 address', 'preset_gateway' => 'Default gateway'];
    @endphp

    <x-ui.page-header title="Organization" description="Basics about your organization" help="Basics about your organization. Everything here is optional and can be changed any time; nothing needs a code change." icon="building-2" />
    @unless($canSave)<x-ui.alert tone="warning">You can view these values. Changing them needs the platform administrator permission.</x-ui.alert>@endunless

    <x-ui.hero data-org-classic :tone="$filledName ? 'success' : 'neutral'" icon="building-2" eyebrow="Your organization" :title="$filledName ? $values['org_name'] : 'Organization name not set'" :dataTitle="$filledName">
        <div class="flex flex-wrap gap-2">
            @if (($values['org_timezone'] ?? '') !== '')<span class="ds-chip" data-tone="info"><x-icon name="clock" :size="14" /><span translate="no">{{ $values['org_timezone'] }}</span></span>@else<span class="ds-chip"><x-icon name="clock" :size="14" /><span>Time zone: server default</span></span>@endif
            @if (($values['org_support_contact'] ?? '') !== '')<span class="ds-chip" data-tone="info"><x-icon name="headset" :size="14" /><span translate="no">{{ $values['org_support_contact'] }}</span></span>@else<span class="ds-chip"><x-icon name="headset" :size="14" /><span>No support contact yet</span></span>@endif
        </div>
    </x-ui.hero>

    {{-- Modern view only: the passport (partials/modern-desk/settings-organization) sits beside the form; it hides the classic summary strip (data-org-classic) and restyles the form in place. --}}
    <div data-org-stage>
    @include('partials.modern-desk.settings-organization')
    <form method="POST" action="{{ route('admin.settings.organization.update') }}" class="grid gap-4 mu-org-form">
        @csrf
        <x-ui.card class="mu-org-page" title="Identity and language" icon="building-2" description="Who you are, and how times and text appear.">
            <div class="grid gap-4 md:grid-cols-2">
                <div>
                    <label class="{{ $label }}" for="org_name">Organization name</label>
                    <input id="org_name" name="org_name" value="{{ old('org_name', $values['org_name']) }}" maxlength="120" class="{{ $input }} @error('org_name') is-invalid @enderror" @disabled(! $canSave) />
                    <x-ui.field-error name="org_name" />
                </div>
                <div>
                    <label class="{{ $label }}" for="org_support_contact">Support contact</label>
                    <input id="org_support_contact" name="org_support_contact" value="{{ old('org_support_contact', $values['org_support_contact']) }}" maxlength="200" placeholder="helpdesk@example.org or extension 1234" class="{{ $input }} @error('org_support_contact') is-invalid @enderror" @disabled(! $canSave) /><x-ui.field-error name="org_support_contact" />
                </div>
                <div>
                    <label class="{{ $label }}" for="org_timezone">Time zone</label>
                    <select id="org_timezone" name="org_timezone" class="{{ $input }} @error('org_timezone') is-invalid @enderror" @disabled(! $canSave)>
                        <option value="">Not set (server default)</option>
                        @foreach($timezones as $zone)
                            <option translate="no" value="{{ $zone }}" @selected(old('org_timezone', $values['org_timezone']) === $zone)>{{ $zone }}</option>
                        @endforeach
                    </select>
                    <p class="ds-help" data-org-timezone-hint>Every time on the dashboard is shown in this zone, and session and maintenance times are read in it. Times already recorded are not converted when you change it, so set it once, at setup.</p>
                    <x-ui.field-error name="org_timezone" />
                </div>
                <div>
                    <label class="{{ $label }}" for="org_locale">Default language</label>
                    <select id="org_locale" name="org_locale" class="{{ $input }} @error('org_locale') is-invalid @enderror" @disabled(! $canSave)>
                        <option value="">Not set (server default)</option>
                        @foreach($locales as $code => $label)
                            <option value="{{ $code }}" @selected(old('org_locale', $values['org_locale']) === $code)>{{ $label }}</option>
                        @endforeach
                    </select><x-ui.field-error name="org_locale" />
                </div>
            </div>
        </x-ui.card>

        <x-ui.card class="mu-org-page" title="Network form presets" icon="network" description="Optional values pre-filled in the DNS and IP policy forms. Leave empty to start with blank fields.">
            <div class="grid gap-4 md:grid-cols-2">
                @foreach($presets as $field => $presetLabel)
                    <div>
                        <label class="ds-label" for="{{ $field }}">{{ $presetLabel }}</label>
                        <input id="{{ $field }}" name="{{ $field }}" value="{{ old($field, $values[$field]) }}" placeholder="192.0.2.1" class="{{ $input }} @error($field) is-invalid @enderror" @disabled(! $canSave) />
                        <x-ui.field-error :name="$field" />
                    </div>
                @endforeach
            </div>
        </x-ui.card>

        @if($canSave)
            <div><x-ui.button variant="primary" type="submit" icon="save">Save</x-ui.button></div>
        @endif
    </form>
    </div>
</x-admin-layout>
