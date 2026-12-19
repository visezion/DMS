{{-- GPO page, Filtering tab: security filtering (Apply Group Policy right) and the WMI filter (GpoFilters). Read live from the DC. --}}
@if ($filteringError)
    <x-ui.alert tone="danger" data-gpo-filtering-error>{{ $filteringError }}</x-ui.alert>
@elseif ($filtering === null)
    <x-ui.alert tone="info">Filtering is read from the domain controller when Group Policy management is available.</x-ui.alert>
@else
    @php $applySids = collect($filtering['security']['apply'])->pluck('sid')->all(); @endphp
    @include('partials.modern-desk.gpo-tab-filtering')
    <x-ui.card title="Security filtering" icon="users" description="Where the GPO is linked decides which OUs it reaches; security filtering decides which computers and people there it applies to. Windows applies the GPO only to members of these groups. Computers keep read access to the GPO in every case, so their own settings keep working." data-gpo-security-filter>
        <p class="text-sm">Applies to now:
            @foreach ($filtering['security']['apply'] as $a)<x-ui.badge :tone="$a['sid'] === \App\Services\GroupPolicy\GpoFilters::AUTHENTICATED_USERS ? 'neutral' : 'info'"><span translate="no">{{ $a['name'] }}</span></x-ui.badge> @endforeach
            @if ($filtering['security']['apply'] === [])<x-ui.badge tone="danger">nobody</x-ui.badge>@endif
        </p>
        @if ($editable)
            <form method="POST" action="{{ route('admin.gpo.security-filter', $guidUrl) }}" class="mt-3 space-y-3">@csrf
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="sids[]" value="{{ \App\Services\GroupPolicy\GpoFilters::AUTHENTICATED_USERS }}" @checked(in_array(\App\Services\GroupPolicy\GpoFilters::AUTHENTICATED_USERS, $applySids, true))> Authenticated Users (every computer and person; the default)</label>
                <div class="grid max-h-72 gap-1 overflow-auto rounded-lg border border-slate-200 p-3 md:grid-cols-2" data-gl-groups>
                    @foreach ($filtering['groups'] as $g)
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="sids[]" value="{{ $g['sid'] }}" @checked(in_array($g['sid'], $applySids, true))> <span translate="no">{{ $g['name'] }}</span></label>
                    @endforeach
                </div>
                <p class="text-xs text-slate-500">To filter by computers, use a group of computer accounts; to filter by people, a group of people (for example a DMS role group). A computer setting applies when the computer is in a chosen group; a user setting when the person is.</p>
                <x-ui.button type="submit" variant="primary">Save security filtering</x-ui.button>
            </form>
        @endif
    </x-ui.card>

    <x-ui.card title="WMI filter" icon="sliders-horizontal" description="A WMI filter is a query each PC runs, for example 'Windows 11 only' or 'laptops only'. The PC skips the GPO when the query finds nothing. Make filters on the WMI filters page." data-gpo-wmi-filter>
        @php $current = collect($filtering['wmi'])->firstWhere('id', $filtering['wmi_current']); @endphp
        <p class="text-sm">Now: @if ($current)<strong translate="no">{{ $current['name'] }}</strong>@elseif ($filtering['wmi_current'])<span class="text-rose-700">a WMI filter that no longer exists (<code>{{ $filtering['wmi_current'] }}</code>)</span>@else none @endif</p>
        @if ($editable)
            <form method="POST" action="{{ route('admin.gpo.wmi-link', $guidUrl) }}" class="mt-3 flex flex-wrap items-end gap-3">@csrf
                <x-ui.field label="WMI filter" for="gpo-wmi"><select id="gpo-wmi" name="filter_id" class="ds-select"><option value="">None</option>@foreach ($filtering['wmi'] as $f)<option value="{{ $f['id'] }}" @selected($f['id'] === $filtering['wmi_current']) translate="no">{{ $f['name'] }}</option>@endforeach</select></x-ui.field>
                <x-ui.button type="submit">Save WMI filter</x-ui.button>
                <a class="text-sm underline" href="{{ route('admin.gpo.wmi') }}">WMI filters</a>
            </form>
        @endif
    </x-ui.card>
@endif
