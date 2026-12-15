<x-admin-layout title="Organization" heading="Organization">
    @php $input = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm'; @endphp

    <x-ui.page-header title="Organization" description="Basics about your organization" help="Basics about your organization. Everything here is optional and can be changed any time; nothing needs a code change." icon="building-2" />
    @unless($canSave)<x-ui.alert tone="warning">You can view these values. Changing them needs the platform administrator permission.</x-ui.alert>@endunless

    <form method="POST" action="{{ route('admin.settings.organization.update') }}" class="rounded-2xl bg-white border border-slate-200 p-4 grid gap-4 md:grid-cols-2">
        @csrf
        <div>
            <label class="text-xs uppercase text-slate-500" for="org_name">Organization name</label>
            <input id="org_name" name="org_name" value="{{ old('org_name', $values['org_name']) }}" maxlength="120" class="{{ $input }} @error('org_name') is-invalid @enderror" @disabled(! $canSave) />
            <x-ui.field-error name="org_name" />
        </div>
        <div>
            <label class="text-xs uppercase text-slate-500" for="org_support_contact">Support contact</label>
            <input id="org_support_contact" name="org_support_contact" value="{{ old('org_support_contact', $values['org_support_contact']) }}" maxlength="200" placeholder="helpdesk@example.org or extension 1234" class="{{ $input }} @error('org_support_contact') is-invalid @enderror" @disabled(! $canSave) /><x-ui.field-error name="org_support_contact" />
        </div>
        <div>
            <label class="text-xs uppercase text-slate-500" for="org_timezone">Time zone</label>
            <select id="org_timezone" name="org_timezone" class="{{ $input }} @error('org_timezone') is-invalid @enderror" @disabled(! $canSave)>
                <option value="">Not set (server default)</option>
                @foreach($timezones as $zone)
                    <option translate="no" value="{{ $zone }}" @selected(old('org_timezone', $values['org_timezone']) === $zone)>{{ $zone }}</option>
                @endforeach
            </select>
            <p class="mt-1 text-xs text-slate-500" data-org-timezone-hint>Every time on the dashboard is shown in this zone, and session and maintenance times are read in it. Times already recorded are not converted when you change it, so set it once, at setup.</p>
            <x-ui.field-error name="org_timezone" />
        </div>
        <div>
            <label class="text-xs uppercase text-slate-500" for="org_locale">Default language</label>
            <select id="org_locale" name="org_locale" class="{{ $input }} @error('org_locale') is-invalid @enderror" @disabled(! $canSave)>
                <option value="">Not set (server default)</option>
                @foreach($locales as $code => $label)
                    <option value="{{ $code }}" @selected(old('org_locale', $values['org_locale']) === $code)>{{ $label }}</option>
                @endforeach
            </select><x-ui.field-error name="org_locale" />
        </div>

        <div class="md:col-span-2 border-t border-slate-100 pt-3">
            <h4 class="text-sm font-medium">Network form presets</h4>
            <p class="text-xs text-slate-500">Optional values pre-filled in the DNS and IP policy forms. Leave empty to start with blank fields.</p>
        </div>
        @foreach(['preset_dns_primary' => 'Preferred DNS server', 'preset_dns_secondary' => 'Alternate DNS server', 'preset_address' => 'Example IPv4 address', 'preset_gateway' => 'Default gateway'] as $field => $label)
            <div>
                <label class="text-xs uppercase text-slate-500" for="{{ $field }}">{{ $label }}</label>
                <input id="{{ $field }}" name="{{ $field }}" value="{{ old($field, $values[$field]) }}" placeholder="192.0.2.1" class="{{ $input }} @error($field) is-invalid @enderror" @disabled(! $canSave) />
                <x-ui.field-error :name="$field" />
            </div>
        @endforeach

        @if($canSave)
            <div class="md:col-span-2"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Save</button></div>
        @endif
    </form>
</x-admin-layout>
