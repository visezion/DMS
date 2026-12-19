<x-admin-layout :title="$image->name" heading="Imaging">
    @php
        $bytes = fn ($b) => $b ? \App\Services\Imaging\ChunkedUploadService::humanBytes((int) $b) : '';
        $statusTone = ['draft' => 'neutral', 'approved' => 'success', 'retired' => 'neutral'];
        $signer = ['pca2011' => 'Microsoft 2011 CA', 'uefi2023' => 'Windows UEFI CA 2023', 'both' => '2011 and 2023 CA', 'unknown' => 'unknown'];
    @endphp
    <div class="space-y-5" data-img-page data-imaging-show="{{ $image->id }}">
        @include('admin.imaging.partials.subnav', ['title' => $image->name, 'description' => 'Versions of this Windows image', 'icon' => 'hard-drive'])

        <a class="mx-back text-sm font-medium underline" href="{{ route('admin.imaging.index') }}"><x-icon name="arrow-left" :size="14" /> <span>Images</span></a>

        @include('admin.imaging.partials.modern-show')

        <div data-img-classic>
        <x-ui.card title="Versions" icon="layers" :description="$image->architecture.' image. Only an approved version can be deployed; a new version must pass its pilot computers before every computer may get it.'" flush>
            @if ($versions->isEmpty())
                <x-ui.empty icon="layers" title="No versions yet" text="Upload a WIM file below (or register one copied to the server), then add it as a version." />
            @else
                <div class="ds-table-wrap"><table class="ds-table" data-imaging-versions>
                    <thead><tr><th>Version</th><th>Windows</th><th>Size</th><th>Generalized</th><th>Boot signer</th><th>Pilot</th>@if ($canManage)<th></th>@endif</tr></thead>
                    <tbody>
                    @foreach ($versions as $v)
                        @php $blocker = $v->fleetBlocker(); @endphp
                        <tr data-imaging-version="{{ $v->id }}" data-status="{{ $v->status }}">
                            <td class="whitespace-nowrap">
                                <strong>v{{ $v->version }}</strong> <x-ui.badge :tone="$statusTone[$v->status] ?? 'neutral'">{{ $v->status }}</x-ui.badge>
                                @if ($v->approved_at)<div class="text-xs text-slate-500">approved {{ $v->approved_at->format('Y-m-d') }}</div>@endif
                            </td>
                            <td>{{ $v->wim_image_name }}<div class="text-xs text-slate-500">{{ $v->edition_id }} · build {{ $v->os_build ?? '?' }} · index {{ $v->wim_index }}</div>@if ($v->notes)<div class="text-xs">{{ $v->notes }}</div>@endif</td>
                            <td class="whitespace-nowrap">{{ $bytes($v->file?->expected_bytes) }}@if ($v->expanded_bytes)<div class="text-xs text-slate-500">{{ $bytes($v->expanded_bytes) }} applied</div>@endif</td>
                            <td>
                                @if ($v->generalized === 'yes')<x-ui.badge tone="success">yes</x-ui.badge>@elseif ($v->generalized === 'no')<x-ui.badge tone="danger">no</x-ui.badge>@else<x-ui.badge tone="warning">unknown</x-ui.badge>@endif
                                <div class="text-xs text-slate-500">{{ ['inspected' => 'read from the image', 'capture' => 'captured by DMS', 'attested' => 'confirmed by an admin'][$v->generalized_source] ?? '' }}</div>
                                @if ($v->contains_agent && $v->agent_sealed)<div class="text-xs text-emerald-700">sealed DMS agent inside (each PC enrols on its own)</div>@elseif ($v->contains_agent)<div class="text-xs text-rose-700">enrolled DMS agent inside</div>@endif
                            </td>
                            <td class="text-xs">{{ $signer[$v->boot_signer] ?? $v->boot_signer }}</td>
                            <td class="whitespace-nowrap">{{ $v->pilot_succeeded }} / {{ $v->pilot_required }}</td>
                            @if ($canManage)
                                <td class="space-y-1">
                                    <div class="flex flex-wrap gap-1">
                                        @if ($v->status === 'approved' && $canDeploy)
                                            <x-ui.button size="sm" variant="primary" icon="hard-drive" :href="route('admin.imaging.deploy', $v)">Deploy…</x-ui.button>
                                        @endif
                                        @if ($v->status !== 'approved')
                                            <form method="POST" action="{{ route('admin.imaging.versions.approve', $v) }}">@csrf<x-ui.button type="submit" size="sm" variant="primary" icon="circle-check" :disabled="$blocker !== null" :title="$blocker">Approve</x-ui.button></form>
                                        @endif
                                        @if ($v->status !== 'retired')
                                            <form method="POST" action="{{ route('admin.imaging.versions.retire', $v) }}" onsubmit="return confirm('Retire v{{ $v->version }}? It will no longer be offered for deployment.')">@csrf<x-ui.button type="submit" size="sm" variant="ghost">Retire</x-ui.button></form>
                                        @endif
                                        @if ($v->status !== 'approved')
                                            <form method="POST" action="{{ route('admin.imaging.versions.destroy', $v) }}" onsubmit="return confirm('Delete v{{ $v->version }} and its file? This cannot be undone.')">@csrf<x-ui.button type="submit" size="sm" variant="danger" icon="trash-2">Delete</x-ui.button></form>
                                        @endif
                                    </div>
                                    @if ($blocker && $v->status !== 'approved')<p class="text-xs text-amber-700" data-imaging-blocker>{{ $blocker }}</p>@endif
                                    <details class="text-sm"><summary class="cursor-pointer text-slate-600">Edit</summary>
                                        <form method="POST" action="{{ route('admin.imaging.versions.update', $v) }}" class="mt-2 space-y-2">@csrf
                                            <x-ui.field label="Notes" :for="'n-'.$v->id"><textarea id="n-{{ $v->id }}" class="ds-input" name="notes" rows="2" maxlength="2000">{{ $v->notes }}</textarea></x-ui.field>
                                            <x-ui.field label="Pilot computers before fleet use" :for="'p-'.$v->id" help="How many computers must re-image successfully with this version before it may go to every computer (0 = none)."><input id="p-{{ $v->id }}" type="number" min="0" max="50" class="ds-input" name="pilot_required" value="{{ $v->pilot_required }}"></x-ui.field>
                                            @if ($v->boot_signer === 'unknown')
                                                <x-ui.field label="Boot signer (if you know it)" :for="'s-'.$v->id" help="Which Microsoft certificate signs the image's boot files. DMS reads it itself when the server has wimlib."><select id="s-{{ $v->id }}" class="ds-select" name="boot_signer"><option value="">unknown</option><option value="pca2011">Microsoft 2011 CA</option><option value="uefi2023">Windows UEFI CA 2023</option><option value="both">both</option></select></x-ui.field>
                                            @endif
                                            <x-ui.button type="submit" size="sm">Save</x-ui.button>
                                        </form>
                                    </details>
                                    @if ($v->status !== 'approved' && ! in_array($v->generalized_source, ['inspected', 'capture'], true))
                                        <details class="text-sm" data-imaging-attest><summary class="cursor-pointer text-slate-600">Confirm what this image is</summary>
                                            <form method="POST" action="{{ route('admin.imaging.versions.attest', $v) }}" class="mt-2 space-y-2">@csrf
                                                <p class="text-xs text-slate-600">{{ $wimlib ? 'DMS could not read this from the image.' : 'This server has no wimlib, so DMS cannot look inside images.' }} Microsoft installation media (install.wim) are generalized and contain no DMS agent. A copy of a running PC is not generalized.</p>
                                                <x-ui.field label="Generalized with sysprep?" :for="'g-'.$v->id"><select id="g-{{ $v->id }}" class="ds-select" name="generalized"><option value="yes">Yes</option><option value="no">No</option></select></x-ui.field>
                                                <x-ui.field label="DMS agent installed inside?" :for="'a-'.$v->id"><select id="a-{{ $v->id }}" class="ds-select" name="contains_agent"><option value="no">No</option><option value="sealed">Yes, sealed (installed with -Sealed or sealed by DMS)</option><option value="yes">Yes, enrolled</option></select></x-ui.field>
                                                <label class="flex items-start gap-2 text-xs"><input type="checkbox" name="confirm" value="1" required> I checked this. Deploying an image that is not generalized breaks the domain trust of every computer that gets it.</label>
                                                <x-ui.button type="submit" size="sm">Confirm</x-ui.button>
                                            </form>
                                        </details>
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
            <div data-img-classic class="space-y-5">
            <x-ui.card title="Add a version" icon="plus" description="Choose a checked WIM file and the Windows edition inside it. The version starts as a draft.">
                @if ($readyFiles->isEmpty())
                    <p class="text-sm text-slate-600">No checked image file is waiting. Upload one or register one below first.</p>
                @else
                    <form method="POST" action="{{ route('admin.imaging.versions.store', $image) }}" class="grid gap-3 md:grid-cols-2" data-imaging-add-version>@csrf
                        <x-ui.field label="Windows edition" for="v-source">
                            <select id="v-source" class="ds-select" name="source" required>
                                @foreach ($readyFiles as $f)
                                    @foreach ($f->metadata['images'] ?? [] as $img)
                                        @continue(! empty($img['not_installable']))
                                        <option value="{{ $f->id }}:{{ $img['index'] }}">{{ $f->file_name }} · {{ $img['index'] }}: {{ $img['name'] }} ({{ $img['architecture'] ?? '?' }}, build {{ $img['build'] ?? '?' }})</option>
                                    @endforeach
                                @endforeach
                            </select>
                        </x-ui.field>
                        <x-ui.field label="Notes (optional)" for="v-notes"><input id="v-notes" class="ds-input" name="notes" maxlength="2000" placeholder="What changed in this version"></x-ui.field>
                        <div class="md:col-span-2"><x-ui.button type="submit" variant="primary" icon="plus">Add version</x-ui.button></div>
                    </form>
                @endif
            </x-ui.card>

            @if ($canCapture)
                <x-ui.card title="Capture a reference PC" icon="monitor-up" description="Set one PC up exactly as the lab needs it, then capture it as a new version. DMS removes its engine and its agent (or keeps the agent sealed, see Sealed agent), runs sysprep, captures the disk in WinPE and gives the PC its name, domain membership and agent back. Use a PC without BitLocker and without DMS Native Protection; a virtual machine is the best reference PC.">
                    <form method="POST" action="{{ route('admin.imaging.capture', $image) }}" class="grid gap-3 md:grid-cols-3" data-imaging-capture>@csrf
                        <x-ui.field label="Reference PC" for="cap-device"><select id="cap-device" class="ds-select" name="device_id" required>@foreach ($devices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select></x-ui.field>
                        <x-ui.field label="Reason" for="cap-reason"><input id="cap-reason" class="ds-input" name="reason" required minlength="5" maxlength="500" placeholder="Spring term software"></x-ui.field>
                        <x-ui.field label="Type CAPTURE to confirm" for="cap-confirm"><input id="cap-confirm" class="ds-input" name="confirm" required autocomplete="off" placeholder="CAPTURE"></x-ui.field>
                        <x-ui.field label="DMS agent in the image" for="cap-seal" help="Sealed: the image carries the agent without identity; every PC made from it enrols into the profile's group on its own, also when another tool deploys it."><select id="cap-seal" class="ds-select" name="seal_profile_id"><option value="">Remove it (DMS installs it after each re-image)</option>@foreach ($sealProfiles as $sp)<option value="{{ $sp->id }}">Keep a sealed agent: {{ $sp->name }}</option>@endforeach</select></x-ui.field>
                        <div class="md:col-span-3"><x-ui.button type="submit" variant="danger" icon="monitor-up">Capture this PC</x-ui.button></div>
                    </form>
                </x-ui.card>
            @endif

            </div>

            <x-ui.card title="Upload a WIM file" icon="upload" description="Large files are sent in pieces and can continue after an interruption. After the upload DMS checks the file (hash, editions inside), which takes a minute or two for a big image.">
                @include('admin.imaging.partials.uploader', ['kind' => 'image', 'accept' => '.wim', 'label' => 'WIM file (an ESD must first be exported to WIM with DISM)'])
            </x-ui.card>

            <x-ui.card title="Register a file already on the server" icon="hard-drive" description="Faster for very large files: copy the WIM to storage/app/imaging/incoming/ on the DMS server (scp, a share), then register it here. It is moved into the library and checked.">
                <form method="POST" action="{{ route('admin.imaging.files.register') }}" class="flex flex-wrap items-end gap-3" data-imaging-register>@csrf
                    <input type="hidden" name="kind" value="image">
                    <x-ui.field label="File name in imaging/incoming" for="r-path"><input id="r-path" class="ds-input" name="path" required maxlength="400" placeholder="win11-edu-24h2.wim"></x-ui.field>
                    <x-ui.button type="submit">Register</x-ui.button>
                </form>
            </x-ui.card>

            @if ($pendingFiles->isNotEmpty())
                <x-ui.card title="Image files not used yet" icon="upload" flush>
                    @include('admin.imaging.partials.files', ['files' => $pendingFiles, 'canManage' => $canManage])
                </x-ui.card>
            @endif

            <div data-img-classic>
            <x-ui.card title="Image settings" icon="settings">
                <form method="POST" action="{{ route('admin.imaging.update', $image) }}" class="grid gap-3 md:grid-cols-2">@csrf
                    <x-ui.field label="Name" for="i-name"><input id="i-name" class="ds-input" name="name" required maxlength="120" value="{{ $image->name }}"></x-ui.field>
                    <x-ui.field label="Description" for="i-desc"><input id="i-desc" class="ds-input" name="description" maxlength="1000" value="{{ $image->description }}"></x-ui.field>
                    <div class="md:col-span-2 flex gap-2">
                        <x-ui.button type="submit">Save</x-ui.button>
                    </div>
                </form>
                @if ($versions->isEmpty())
                    <form method="POST" action="{{ route('admin.imaging.destroy', $image) }}" class="mt-3" onsubmit="return confirm('Delete this image?')">@csrf<x-ui.button type="submit" variant="danger" icon="trash-2">Delete image</x-ui.button></form>
                @endif
            </x-ui.card>
            </div>
        @endif
    </div>
</x-admin-layout>
