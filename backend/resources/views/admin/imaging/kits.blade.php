<x-admin-layout title="USB imaging kits" heading="Imaging">
    <div class="space-y-5" data-img-page data-imaging-kits>
        @include('admin.imaging.partials.subnav', ['title' => 'USB imaging kits', 'description' => 'Image new or broken PCs from a stick', 'icon' => 'usb'])

        @include('admin.imaging.partials.modern-kits')

        <div data-img-classic class="space-y-5">
        <x-ui.alert tone="info">
            <div>
                A kit puts an approved image on PCs that cannot re-image themselves (new, empty or broken). Build the stick on a Windows PC that has the
                Microsoft ADK: download the <a class="underline" href="{{ route('admin.imaging.kits.tool') }}">DMS kit tool</a> and the kit configuration, then run
                <code>New-DmsImagingKit.ps1 -Config dms-kit.json -DiskNumber &lt;n&gt;</code> (a 32 GB stick or larger; it is erased).
                Boot a PC from the stick: it chooses the internal disk (asks you to type its number unless the kit allows unattended wiping), applies the image,
                names the PC from the pattern, enrols it into the group and DMS joins it to the domain.
            </div>
        </x-ui.alert>

        <x-ui.card title="Kits" icon="usb" flush>
            @if ($kits->isEmpty())
                <x-ui.empty icon="usb" title="No kit yet" text="Create one below (it needs an approved version that passed its pilot)." />
            @else
                <div class="ds-table-wrap"><table class="ds-table" data-imaging-kit-list>
                    <thead><tr><th>Kit</th><th>Image</th><th>Group, names</th><th>Used</th><th>Valid until</th>@if ($canDeploy)<th></th>@endif</tr></thead>
                    <tbody>
                    @foreach ($kits as $k)
                        <tr data-imaging-kit="{{ $k->id }}">
                            <td><strong>{{ $k->name }}</strong>@if ($k->unattended_wipe)<div class="text-xs text-amber-700">wipes without asking when there is one disk</div>@endif</td>
                            <td>{{ $k->version?->image?->name }} v{{ $k->version?->version }}</td>
                            <td>{{ $groups->get($k->group_id)?->name ?? 'deleted group' }}<div class="text-xs"><code>{{ $k->name_pattern }}</code>{{ $k->domain_join ? ', joins the domain' : '' }}</div></td>
                            <td>{{ (int) ($k->token?->use_count ?? 0) }} / {{ $k->max_uses }}</td>
                            <td class="text-xs">{{ $k->revoked_at ? 'revoked' : $k->expires_at->format('Y-m-d') }}</td>
                            @if ($canDeploy)
                                <td class="whitespace-nowrap">
                                    @if ($k->isUsable())
                                        <form method="POST" action="{{ route('admin.imaging.kits.configuration', $k) }}" class="inline" onsubmit="return confirm('Download the kit configuration? It contains a new enrollment token; sticks built from an earlier download stop enrolling new PCs.')">@csrf<x-ui.button type="submit" size="sm" icon="download">Configuration</x-ui.button></form>
                                        <form method="POST" action="{{ route('admin.imaging.kits.revoke', $k) }}" class="inline" onsubmit="return confirm('Revoke this kit? Its sticks stop enrolling PCs.')">@csrf<x-ui.button type="submit" size="sm" variant="danger">Revoke</x-ui.button></form>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-ui.card>

        @if ($canDeploy)
            <x-ui.card title="Create a kit" icon="plus">
                @if ($versions->isEmpty())
                    <p class="text-sm text-slate-600">No approved version has passed its pilot yet.</p>
                @else
                    <form method="POST" action="{{ route('admin.imaging.kits.store') }}" class="grid gap-3 md:grid-cols-3" data-imaging-kit-create>@csrf
                        <x-ui.field label="Name" for="k-name"><input id="k-name" class="ds-input" name="name" required maxlength="120" value="{{ old('name', 'Lab 2 kit') }}"></x-ui.field>
                        <x-ui.field label="Image version" for="k-version"><select id="k-version" class="ds-select" name="golden_image_version_id">@foreach ($versions as $v)<option value="{{ $v->id }}">{{ $v->image->name }} v{{ $v->version }}</option>@endforeach</select></x-ui.field>
                        <x-ui.field label="Group the PCs join" for="k-group"><select id="k-group" class="ds-select" name="group_id">@foreach ($groups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach</select></x-ui.field>
                        <x-ui.field label="Computer names" for="k-pattern" help="Prefix (up to 10 characters) + {serial}, {mac} or {n:3} (a counter). Names are cut to 15 characters."><input id="k-pattern" class="ds-input" name="name_pattern" required maxlength="40" value="{{ old('name_pattern', 'LAB2-{serial}') }}"></x-ui.field>
                        <x-ui.field label="PCs it may enrol" for="k-uses"><input id="k-uses" type="number" min="1" max="1000" class="ds-input" name="max_uses" value="{{ old('max_uses', 30) }}"></x-ui.field>
                        <x-ui.field label="Valid for days" for="k-days"><input id="k-days" type="number" min="1" max="30" class="ds-input" name="days" value="{{ old('days', 14) }}"></x-ui.field>
                        <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="domain_join" value="1" checked> Join the PCs to the domain (offline, after they enrol)</label>
                        <label class="flex items-start gap-2 text-sm md:col-span-2"><input type="checkbox" name="unattended_wipe" value="1"> Wipe without asking when the PC has exactly one internal disk (for mass imaging; otherwise someone types the disk number)</label>
                        <div class="md:col-span-3"><x-ui.button type="submit" variant="primary" icon="plus">Create kit</x-ui.button></div>
                    </form>
                @endif
            </x-ui.card>
        @endif
        </div>
    </div>
</x-admin-layout>
