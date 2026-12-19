<x-admin-layout title="Boot environments" heading="Imaging">
    @php
        $signer = ['pca2011' => 'Microsoft 2011 CA', 'uefi2023' => 'Windows UEFI CA 2023', 'both' => '2011 and 2023 CA', 'unknown' => 'unknown'];
        $tone = ['draft' => 'neutral', 'active' => 'success', 'retired' => 'neutral'];
        $readyWim = $wimFiles->where('status', 'ready');
        $readySdi = $sdiFiles->where('status', 'ready');
    @endphp
    <div class="space-y-5" data-img-page data-imaging-boot>
        @include('admin.imaging.partials.subnav', ['title' => 'Boot environments', 'description' => 'The WinPE computers use to re-image', 'icon' => 'usb'])

        @include('admin.imaging.partials.modern-boot')

        <div class="space-y-5" data-img-classic>
        <x-ui.alert tone="info">
            <div>
                A computer re-images itself by starting a small Windows (WinPE) from its own disk. DMS does not ship WinPE: build it once on any
                Windows PC with the free Microsoft ADK and its WinPE add-on, using <code>dmsfreeze recovery build-winpe</code>, then upload the
                resulting <code>boot.wim</code> and <code>boot.sdi</code> here. Rebuild it with a current ADK when your PCs move to the Windows UEFI CA 2023 boot files.
            </div>
        </x-ui.alert>

        <x-ui.card title="Boot environments" icon="usb" flush>
            @if ($environments->isEmpty())
                <x-ui.empty icon="usb" title="None yet" text="Upload boot.wim and boot.sdi below, then add and activate a boot environment." />
            @else
                <div class="ds-table-wrap"><table class="ds-table" data-imaging-boot-list>
                    <thead><tr><th>Name</th><th>State</th><th>Architecture</th><th>ADK</th><th>Boot signer</th><th>Drivers added</th>@if ($canManage)<th></th>@endif</tr></thead>
                    <tbody>
                    @foreach ($environments as $env)
                        <tr data-imaging-boot-env="{{ $env->id }}" data-status="{{ $env->status }}">
                            <td><strong translate="no">{{ $env->label }}</strong><div class="text-xs text-slate-500" translate="no">boot.wim {{ \App\Services\Imaging\ChunkedUploadService::humanBytes((int) $env->wimFile?->expected_bytes) }}, SHA-256 {{ substr((string) $env->wimFile?->sha256, 0, 12) }}…</div>@if ($env->notes)<div class="text-xs" translate="no">{{ $env->notes }}</div>@endif</td>
                            <td><x-ui.badge :tone="$tone[$env->status] ?? 'neutral'">{{ $env->status }}</x-ui.badge></td>
                            <td translate="no">{{ $env->architecture }}</td>
                            <td>@if ($env->adk_version)<span translate="no">{{ $env->adk_version }}</span>@else not given @endif</td>
                            <td class="text-xs">{{ $signer[$env->boot_signer] ?? $env->boot_signer }}</td>
                            <td class="text-xs">@if ($env->drivers)<span translate="no">{{ implode(', ', $env->drivers) }}</span>@else none (only drivers built into Windows) @endif</td>
                            @if ($canManage)
                                <td class="whitespace-nowrap">
                                    @if ($env->status !== 'active')
                                        <form method="POST" action="{{ route('admin.imaging.boot.activate', $env) }}" class="inline">@csrf<x-ui.button type="submit" size="sm" variant="primary">Activate</x-ui.button></form>
                                        <form method="POST" action="{{ route('admin.imaging.boot.destroy', $env) }}" class="inline" onsubmit="return confirm('Delete this boot environment and its files?')">@csrf<x-ui.button type="submit" size="sm" variant="danger" icon="trash-2">Delete</x-ui.button></form>
                                    @else
                                        <form method="POST" action="{{ route('admin.imaging.boot.retire', $env) }}" class="inline" onsubmit="return confirm('Retire the active boot environment? Computers cannot re-image until another one is active.')">@csrf<x-ui.button type="submit" size="sm" variant="ghost">Retire</x-ui.button></form>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-ui.card>
        </div>

        @if ($canManage)
            <div data-img-classic>
            <x-ui.card title="Add a boot environment" icon="plus" description="Choose the checked boot.wim and boot.sdi of one build.">
                @if ($readyWim->isEmpty() || $readySdi->isEmpty())
                    <p class="text-sm text-slate-600">Upload a boot.wim and a boot.sdi below first.</p>
                @else
                    <form method="POST" action="{{ route('admin.imaging.boot.store') }}" class="grid gap-3 md:grid-cols-2" data-imaging-boot-create>@csrf
                        <x-ui.field label="Name" for="b-label"><input id="b-label" class="ds-input" name="label" required maxlength="120" value="{{ old('label') }}" placeholder="WinPE 24H2 with Intel RST"></x-ui.field>
                        <x-ui.field label="ADK version (optional)" for="b-adk"><input id="b-adk" class="ds-input" name="adk_version" maxlength="40" value="{{ old('adk_version') }}" placeholder="10.1.26100.2454"></x-ui.field>
                        <x-ui.field label="boot.wim" for="b-wim"><select id="b-wim" class="ds-select" name="wim_file_id" required>@foreach ($readyWim as $f)<option value="{{ $f->id }}" translate="no">{{ $f->file_name }} ({{ $f->created_at?->format('Y-m-d H:i') }})</option>@endforeach</select></x-ui.field>
                        <x-ui.field label="boot.sdi" for="b-sdi"><select id="b-sdi" class="ds-select" name="sdi_file_id" required>@foreach ($readySdi as $f)<option value="{{ $f->id }}" translate="no">{{ $f->file_name }} ({{ $f->created_at?->format('Y-m-d H:i') }})</option>@endforeach</select></x-ui.field>
                        <x-ui.field label="Boot signer" for="b-signer" help="Built with ADK 10.1.26100.2454 or later and /bootex: Windows UEFI CA 2023. Older ADK: Microsoft 2011 CA."><select id="b-signer" class="ds-select" name="boot_signer"><option value="unknown">I do not know</option><option value="pca2011">Microsoft 2011 CA</option><option value="uefi2023">Windows UEFI CA 2023</option><option value="both">both</option></select></x-ui.field>
                        <x-ui.field label="Storage and network drivers added (one per line, optional)" for="b-drivers" help="Used to warn before re-imaging a computer whose disk controller WinPE would not see (for example Intel VMD/RST)."><textarea id="b-drivers" class="ds-input" name="drivers" rows="3" maxlength="4000">{{ old('drivers') }}</textarea></x-ui.field>
                        <x-ui.field label="Notes (optional)" for="b-notes"><input id="b-notes" class="ds-input" name="notes" maxlength="2000" value="{{ old('notes') }}"></x-ui.field>
                        <div class="md:col-span-2"><x-ui.button type="submit" variant="primary" icon="plus">Add boot environment</x-ui.button></div>
                    </form>
                @endif
            </x-ui.card>
            </div>

            <div class="grid gap-5 md:grid-cols-2">
                <x-ui.card title="Upload boot.wim" icon="upload">
                    @include('admin.imaging.partials.uploader', ['kind' => 'boot_wim', 'accept' => '.wim', 'label' => 'boot.wim (WinPE built by dmsfreeze recovery build-winpe)'])
                </x-ui.card>
                <x-ui.card title="Upload boot.sdi" icon="upload">
                    @include('admin.imaging.partials.uploader', ['kind' => 'boot_sdi', 'accept' => '.sdi', 'label' => 'boot.sdi (ADK folder Media\\Boot)'])
                </x-ui.card>
            </div>

            @if ($wimFiles->isNotEmpty() || $sdiFiles->isNotEmpty())
                <x-ui.card title="Boot files not used yet" icon="upload" flush>
                    @include('admin.imaging.partials.files', ['files' => $wimFiles->concat($sdiFiles), 'canManage' => $canManage])
                </x-ui.card>
            @endif
        @endif
    </div>
</x-admin-layout>
