<x-admin-layout title="Driver packs" heading="Imaging">
    <div class="space-y-5" data-img-page data-imaging-drivers>
        @include('admin.imaging.partials.subnav', ['title' => 'Driver packs', 'description' => 'Drivers added to images per PC model', 'icon' => 'cpu'])

        @include('admin.imaging.partials.modern-drivers')

        <div class="space-y-5" data-img-classic>
        <x-ui.alert tone="info">
            <div>
                After an image is applied, DMS adds the drivers of the matching pack offline (<code>dism /Add-Driver</code>), so one image works on
                different models. A pack is a zip of extracted driver folders (with .inf files), not an installer. Unsigned drivers are not added.
            </div>
        </x-ui.alert>

        <x-ui.card title="Driver packs" icon="cpu" flush>
            @if ($packs->isEmpty())
                <x-ui.empty icon="cpu" title="None yet" text="Computers that Windows already supports need no pack. Add one per model that needs extra drivers." />
            @else
                <div class="ds-table-wrap"><table class="ds-table" data-imaging-packs>
                    <thead><tr><th>Name</th><th>For</th><th>Contents</th><th>State</th>@if ($canManage)<th></th>@endif</tr></thead>
                    <tbody>
                    @foreach ($packs as $pack)
                        <tr data-imaging-pack="{{ $pack->id }}">
                            <td><strong translate="no">{{ $pack->label }}</strong>@if ($pack->notes)<div class="text-xs" translate="no">{{ $pack->notes }}</div>@endif</td>
                            <td><span translate="no">{{ $pack->manufacturer }} {{ $pack->model }}</span>@if ($pack->sku)<div class="text-xs text-slate-500">SKU <span translate="no">{{ $pack->sku }}</span></div>@endif<div class="text-xs text-slate-500" translate="no">{{ $pack->architecture }}</div></td>
                            <td class="text-xs"><span translate="no">{{ (int) ($pack->file?->metadata['inf_files'] ?? 0) }}</span> drivers, <span translate="no">{{ \App\Services\Imaging\ChunkedUploadService::humanBytes((int) $pack->file?->expected_bytes) }}</span></td>
                            <td><x-ui.badge :tone="$pack->status === 'active' ? 'success' : 'neutral'">{{ $pack->status === 'active' ? 'used' : 'not used' }}</x-ui.badge></td>
                            @if ($canManage)
                                <td class="whitespace-nowrap">
                                    <form method="POST" action="{{ route('admin.imaging.drivers.toggle', $pack) }}" class="inline">@csrf<x-ui.button type="submit" size="sm" variant="ghost">{{ $pack->status === 'active' ? 'Stop using' : 'Use again' }}</x-ui.button></form>
                                    <form method="POST" action="{{ route('admin.imaging.drivers.destroy', $pack) }}" class="inline" onsubmit="return confirm('Delete this driver pack?')">@csrf<x-ui.button type="submit" size="sm" variant="danger" icon="trash-2">Delete</x-ui.button></form>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-ui.card>

        <x-ui.card title="Models in your fleet" icon="monitor" description="Reported by the agents. Use exactly these names for a pack." flush>
            @if ($models === [])
                <x-ui.empty icon="monitor" title="No model reported yet" text="The agents report manufacturer and model with their inventory." />
            @else
                <div class="ds-table-wrap"><table class="ds-table" data-imaging-models>
                    <thead><tr><th>Manufacturer</th><th>Model</th><th>Computers</th><th>Pack</th></tr></thead>
                    <tbody>
                    @foreach ($models as $m)
                        @php $covered = $packs->first(fn ($p) => $p->matches($m['manufacturer'], $m['model'], $m['sku'])); @endphp
                        <tr><td translate="no">{{ $m['manufacturer'] }}</td><td><span translate="no">{{ $m['model'] }}</span>@if ($m['sku'])<div class="text-xs text-slate-500">SKU <span translate="no">{{ $m['sku'] }}</span></div>@endif</td><td translate="no">{{ $m['count'] }}</td><td>@if ($covered)<span translate="no">{{ $covered->label }}</span>@else none @endif</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-ui.card>

        </div>

        @if ($canManage)
            @php $readyFiles = $files->where('status', 'ready'); @endphp
            <div data-img-classic>
            <x-ui.card title="Add a driver pack" icon="plus">
                @if ($readyFiles->isEmpty())
                    <p class="text-sm text-slate-600">Upload a driver zip below first.</p>
                @else
                    <form method="POST" action="{{ route('admin.imaging.drivers.store') }}" class="grid gap-3 md:grid-cols-3" data-imaging-pack-create>@csrf
                        <x-ui.field label="Name" for="d-label"><input id="d-label" class="ds-input" name="label" required maxlength="120" value="{{ old('label') }}" placeholder="Dell OptiPlex 7010 - Windows 11"></x-ui.field>
                        <x-ui.field label="Manufacturer" for="d-man"><input id="d-man" class="ds-input" name="manufacturer" required maxlength="120" value="{{ old('manufacturer') }}" placeholder="Dell Inc."></x-ui.field>
                        <x-ui.field label="Model" for="d-model"><input id="d-model" class="ds-input" name="model" required maxlength="160" value="{{ old('model') }}" placeholder="OptiPlex 7010"></x-ui.field>
                        <x-ui.field label="SKU (optional)" for="d-sku"><input id="d-sku" class="ds-input" name="sku" maxlength="80" value="{{ old('sku') }}"></x-ui.field>
                        <x-ui.field label="Architecture" for="d-arch"><select id="d-arch" class="ds-select" name="architecture"><option value="amd64">amd64</option><option value="arm64">arm64</option></select></x-ui.field>
                        <x-ui.field label="Driver zip" for="d-file"><select id="d-file" class="ds-select" name="file_id" required>@foreach ($readyFiles as $f)<option value="{{ $f->id }}" translate="no">{{ $f->file_name }} ({{ (int) ($f->metadata['inf_files'] ?? 0) }} drivers)</option>@endforeach</select></x-ui.field>
                        <x-ui.field label="Notes (optional)" for="d-notes"><input id="d-notes" class="ds-input" name="notes" maxlength="2000" value="{{ old('notes') }}"></x-ui.field>
                        <div class="md:col-span-3"><x-ui.button type="submit" variant="primary" icon="plus">Add driver pack</x-ui.button></div>
                    </form>
                @endif
            </x-ui.card>
            </div>

            <x-ui.card title="Upload a driver zip" icon="upload">
                @include('admin.imaging.partials.uploader', ['kind' => 'driver_pack', 'accept' => '.zip', 'label' => 'Zip of extracted driver folders'])
            </x-ui.card>

            @if ($files->isNotEmpty())
                <x-ui.card title="Driver zips not used yet" icon="upload" flush>
                    @include('admin.imaging.partials.files', ['files' => $files, 'canManage' => $canManage])
                </x-ui.card>
            @endif
        @endif
    </div>
</x-admin-layout>
