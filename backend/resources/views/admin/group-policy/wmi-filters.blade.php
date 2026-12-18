<x-admin-layout title="WMI filters" heading="Group Policy">
    @php $canWrite = $canManage && $capability->available; @endphp
    <div class="space-y-5" data-gpo-wmi-page>
        @include('admin.group-policy.partials.subnav', ['title' => 'WMI filters', 'description' => 'Queries that decide on each PC whether a GPO applies'])

        @include('partials.modern-desk.gpo-wmi')

        <div data-gl-classic>
        <x-ui.card title="WMI filters in the domain" icon="sliders-horizontal" description="Each PC runs the queries of the filter linked to a GPO; when they find nothing, the PC skips that GPO. Link a filter on the GPO page (Filtering). A filter that GPOs still use cannot be deleted." flush>
            @if ($filters === [])
                <x-ui.empty title="No WMI filters yet" text="Create one below, for example Windows 11 only." />
            @else
                <div class="ds-table-wrap">
                    <table class="ds-table">
                        <thead><tr><th>Name</th><th>Queries</th><th>Used by</th>@if ($canWrite)<th></th>@endif</tr></thead>
                        <tbody>
                            @foreach ($filters as $f)
                                <tr data-wmi-filter="{{ $f['id'] }}">
                                    <td><strong translate="no">{{ $f['name'] }}</strong>@if ($f['description'])<p class="text-xs text-slate-500" translate="no">{{ $f['description'] }}</p>@endif</td>
                                    <td>@foreach ($f['queries'] as $q)<p><code translate="no">{{ $q['namespace'] }}: {{ $q['query'] }}</code></p>@endforeach</td>
                                    <td>@forelse ($f['used_by'] as $g)<p><a class="underline" href="{{ route('admin.gpo.show', trim($g, '{}')).'?tab=filtering' }}" translate="no">{{ $gpoNames[$g] ?? $g }}</a></p>@empty <span class="text-slate-500">no GPO</span>@endforelse</td>
                                    @if ($canWrite)
                                        <td>@if ($f['used_by'] === [])<form method="POST" action="{{ route('admin.gpo.wmi.destroy', trim($f['id'], '{}')) }}" onsubmit="return confirm('Delete this WMI filter?')">@csrf<x-ui.button type="submit" size="sm" variant="danger" icon="trash-2">Delete</x-ui.button></form>@endif</td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.card>
        </div>

        @if ($canWrite)
            <x-ui.card title="Create a WMI filter" icon="plus" :description='"Up to 10 WQL queries; the GPO applies when every query finds something. Test a query on a PC first, for example in PowerShell: Get-CimInstance -Query \"SELECT * FROM Win32_OperatingSystem WHERE Version LIKE \x2710.0.2%\x27\"."'>
                <form method="POST" action="{{ route('admin.gpo.wmi.store') }}" class="space-y-3" data-wmi-create>@csrf
                    <div class="grid gap-3 md:grid-cols-2">
                        <x-ui.field label="Name" for="wmi-name"><input id="wmi-name" class="ds-input" name="name" required maxlength="200" value="{{ old('name') }}" placeholder="Windows 11 only"></x-ui.field>
                        <x-ui.field label="Description" for="wmi-desc"><input id="wmi-desc" class="ds-input" name="description" maxlength="1000" value="{{ old('description') }}"></x-ui.field>
                    </div>
                    @for ($i = 0; $i < 3; $i++)
                        <div class="grid gap-3 md:grid-cols-4">
                            <x-ui.field :label="'Namespace '.($i + 1)" :for="'wmi-ns-'.$i"><input id="wmi-ns-{{ $i }}" class="ds-input" name="namespace[]" value="{{ old('namespace.'.$i, 'root\\CIMv2') }}"></x-ui.field>
                            <div class="md:col-span-3"><x-ui.field :label="'Query '.($i + 1)" :for="'wmi-q-'.$i"><input id="wmi-q-{{ $i }}" class="ds-input" name="query[]" maxlength="2000" value="{{ old('query.'.$i) }}" @if ($i === 0) required placeholder="SELECT * FROM Win32_OperatingSystem WHERE Version LIKE '10.0.2%' AND ProductType = 1" @endif></x-ui.field></div>
                        </div>
                    @endfor
                    <x-ui.button type="submit" variant="primary" icon="plus">Create WMI filter</x-ui.button>
                </form>
            </x-ui.card>
        @endif
    </div>
</x-admin-layout>
