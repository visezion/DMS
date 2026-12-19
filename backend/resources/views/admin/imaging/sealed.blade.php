<x-admin-layout title="Sealed agent" heading="Imaging">
    <div class="space-y-5" data-img-page data-imaging-sealed>
        @include('admin.imaging.partials.subnav', ['title' => 'Sealed agent', 'description' => 'Agent in a golden image, one identity per PC', 'icon' => 'lock-keyhole'])

        @include('admin.imaging.partials.modern-sealed')

        <div data-img-classic class="space-y-5">
        <x-ui.alert tone="info">
            <div>
                A sealed agent is installed in a reference PC but has no identity: only the server address and the image token of a profile below.
                It stays silent on the reference PC. After <code>sysprep /generalize</code>, every PC made from the image (by DMS, a USB kit or any other
                imaging tool) creates its own keys at first start and enrols into the profile's group by itself. Images with a sealed agent can be approved
                for fleet use; images with an enrolled agent cannot.
            </div>
        </x-ui.alert>

        @if ($revealed)
            <x-ui.card icon="key-round" data-imaging-seal-token>
                <h2 class="ds-card__title mb-3"><x-icon name="key-round" :size="16" /><span>Image token of</span> <span translate="no">{{ $revealed['profile']->name }}</span></h2>
                <x-ui.alert tone="warning"><div><span>Anyone with this token can enrol PCs into</span> <strong>@if ($revealed['profile']->group)<span translate="no">{{ $revealed['profile']->group->name }}</span>@else<span>the group</span>@endif</strong><span>.</span> <span>This stays so until the profile expires or is revoked. It is baked into every image sealed with it: revoke the profile if an image leaks.</span></div></x-ui.alert>
                <p class="mt-3 text-sm font-medium"><span>Token</span></p>
                <pre class="mt-1 select-all whitespace-pre-wrap break-all rounded bg-slate-100 p-2 text-xs" data-seal-token>{{ $revealed['token'] }}</pre>
                <p class="mt-3 text-sm font-medium"><span>Install a sealed agent on a fresh reference PC (never enrolled)</span></p>
                <pre class="mt-1 overflow-x-auto whitespace-pre-wrap break-all rounded bg-slate-100 p-2 text-xs" data-seal-commands>{{ $revealed['commands'] }}</pre>
                <p class="mt-2 text-xs text-slate-600"><span>A reference PC that already has an enrolled agent is sealed from the "Seal a reference PC" section below instead.</span> <span>Or capture it through DMS and choose "Keep a sealed agent" under "DMS agent in the image".</span></p>
            </x-ui.card>
        @endif

        <x-ui.card title="Profiles" icon="lock-keyhole" flush>
            @if ($profiles->isEmpty())
                <x-ui.empty icon="lock-keyhole" title="No profile yet" text="Create one below; it gives you the image token." />
            @else
                <div class="ds-table-wrap"><table class="ds-table" data-imaging-seal-list>
                    <thead><tr><th>Profile</th><th>Group</th><th>PCs enrolled</th><th>Valid until</th><th>State</th>@if ($canDeploy)<th></th>@endif</tr></thead>
                    <tbody>
                    @foreach ($profiles as $p)
                        <tr data-imaging-seal-profile="{{ $p->id }}">
                            <td><strong>{{ $p->name }}</strong><div class="text-xs text-slate-600">{{ $p->domain_join ? 'joins the domain' : 'no domain join' }}, {{ $p->reuse_records ? 'keeps the record of a known PC' : 'always a new record' }}</div></td>
                            <td>{{ $p->group?->name ?? 'deleted group' }}</td>
                            <td>{{ (int) ($p->token?->use_count ?? 0) }} / {{ $p->max_uses }}</td>
                            <td class="text-xs">{{ \App\Support\Protection\ProtectionFormat::dateTime($p->expires_at) }}</td>
                            <td>@include('admin.imaging.partials.status-badge', ['status' => $p->state()])</td>
                            @if ($canDeploy)
                                <td class="whitespace-nowrap">
                                    @if ($p->state() === 'active')
                                        <form method="POST" action="{{ route('admin.imaging.sealed.token', $p) }}" class="inline">@csrf<x-ui.button type="submit" size="sm" icon="key-round">Show token</x-ui.button></form>
                                        <form method="POST" action="{{ route('admin.imaging.sealed.revoke', $p) }}" class="inline" onsubmit="return confirm('Revoke this profile? Images sealed with it stop enrolling new PCs (PCs already enrolled keep working).')">@csrf<x-ui.button type="submit" size="sm" variant="danger">Revoke</x-ui.button></form>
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
            <x-ui.card title="Create a profile" icon="plus">
                <form method="POST" action="{{ route('admin.imaging.sealed.store') }}" class="grid gap-3 md:grid-cols-3" data-imaging-seal-create>@csrf
                    <x-ui.field label="Name" for="s-name"><input id="s-name" class="ds-input" name="name" required maxlength="120" value="{{ old('name', 'Lab image 2027') }}"></x-ui.field>
                    <x-ui.field label="Group the PCs join" for="s-group"><select id="s-group" class="ds-select" name="group_id">@foreach ($groups as $g)<option value="{{ $g->id }}" @selected((string) old('group_id') === (string) $g->id)>{{ $g->name }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="PCs it may enrol" for="s-uses"><input id="s-uses" type="number" min="1" max="5000" class="ds-input" name="max_uses" value="{{ old('max_uses', 200) }}"></x-ui.field>
                    <x-ui.field label="Valid for days" for="s-days" help="As long as the image will be used (up to 2 years)."><input id="s-days" type="number" min="1" max="730" class="ds-input" name="days" value="{{ old('days', 365) }}"></x-ui.field>
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="domain_join" value="1" @checked(old('domain_join'))> Join the PCs to the domain after they enrol (offline domain join; for images deployed without their own domain join)</label>
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="reuse_records" value="1" @checked($errors->any() ? old('reuse_records') : true)> Keep the record of a PC that was in the group before (same SMBIOS UUID and serial number, silent for {{ \App\Services\Imaging\AgentSealService::REUSE_SILENT_MINUTES }} minutes)</label>
                    <div class="md:col-span-3"><x-ui.button type="submit" variant="primary" icon="plus">Create profile</x-ui.button></div>
                </form>
            </x-ui.card>

            @php $active = $profiles->filter(fn ($p) => $p->state() === 'active'); @endphp
            <x-ui.card title="Seal a reference PC" icon="lock">
                <p class="text-sm text-slate-600 mb-3">For a reference PC whose agent is enrolled (agent {{ $minAgent }} or newer). At its next check-in the agent removes its identity (keys, certificate, device id) and keeps only the image token; its record here stops reporting. Run <code>sysprep /generalize /oobe /shutdown</code> next and capture the image. Not for a PC with Native Protection.</p>
                @if ($active->isEmpty())
                    <p class="text-sm text-slate-600">Create a profile first.</p>
                @else
                    <form method="POST" action="{{ route('admin.imaging.sealed.seal', $active->first()) }}" class="grid gap-3 md:grid-cols-3" data-imaging-seal-pc
                          onsubmit="this.action = this.dataset.base.replace('__P__', this.querySelector('[name=profile]').value)" data-base="{{ route('admin.imaging.sealed.seal', ['profile' => '__P__']) }}">@csrf
                        <x-ui.field label="Reference PC" for="s-device"><select id="s-device" class="ds-select" name="device_id">@foreach ($devices as $d)<option value="{{ $d->id }}" translate="no" @selected((string) old('device_id') === (string) $d->id)>{{ $d->hostname }} ({{ __('imaging.agent_label') }} {{ $d->agent_version ?: '?' }})</option>@endforeach</select></x-ui.field>
                        <x-ui.field label="Profile" for="s-profile"><select id="s-profile" class="ds-select" name="profile">@foreach ($active as $p)<option value="{{ $p->id }}" @selected((string) old('profile') === (string) $p->id)>{{ $p->name }}</option>@endforeach</select></x-ui.field>
                        <x-ui.field label="Reason" for="s-reason"><input id="s-reason" class="ds-input" name="reason" required minlength="5" maxlength="500" value="{{ old('reason') }}"></x-ui.field>
                        <x-ui.field label="Type SEAL to confirm" for="s-confirm" help="Type the word SEAL in capital letters, in English, whatever the language of the page."><input id="s-confirm" class="ds-input" name="confirm" required autocomplete="off"></x-ui.field>
                        <div class="md:col-span-3"><x-ui.button type="submit" variant="danger" icon="lock">Seal this PC</x-ui.button></div>
                    </form>
                @endif
            </x-ui.card>
        @endif
        </div>
    </div>
</x-admin-layout>
