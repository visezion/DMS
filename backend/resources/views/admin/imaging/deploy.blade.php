<x-admin-layout :title="'Deploy '.$version->image->name.' v'.$version->version" heading="Imaging">
    <div class="space-y-5" data-img-page data-imaging-deploy>
        @include('admin.imaging.partials.subnav', ['title' => 'Re-image computers', 'description' => 'Put this image version on PCs', 'icon' => 'hard-drive'])

        @include('admin.imaging.partials.modern-deploy')

        <div class="space-y-5" data-img-classic>
        <x-ui.alert tone="warning">
            <div>
                <strong translate="no">{{ $version->image->name }} v{{ $version->version }}</strong> (<span translate="no">{{ $version->wim_image_name }}</span>, build <span translate="no">{{ $version->os_build ?? '?' }}</span>).
                Each PC downloads the image, restarts into WinPE and comes back with this Windows: <strong>everything on its drive C: is replaced</strong>.
                It keeps its name, DMS record and groups, rejoins the domain by itself and re-installs the DMS agent and protection engine.
                Data on other drives is not touched. BitLocker must be off.
            </div>
        </x-ui.alert>
        @if ($blocker)<x-ui.alert tone="danger" data-imaging-version-blocker>{{ $blocker }}</x-ui.alert>@endif

        <ol class="ds-steps">
        <x-ui.step :number="1" :state="$review ? 'done' : 'current'" title="Choose the computers">
        <x-ui.card icon="monitor">
            <form method="POST" action="{{ route('admin.imaging.deploy.review', $version) }}" class="grid gap-3 md:grid-cols-2" data-imaging-choose>@csrf
                <x-ui.field label="A whole group" for="d-group"><select id="d-group" class="ds-select" name="group_id"><option value="">none</option>@foreach ($groups as $g)<option value="{{ $g->id }}" translate="no">{{ $g->name }}</option>@endforeach</select></x-ui.field>
                <x-ui.field label="And/or single computers (Ctrl+click for several)" for="d-devices"><select id="d-devices" class="ds-select" name="device_ids[]" multiple size="8">@foreach ($devices as $d)<option value="{{ $d->id }}" translate="no">{{ $d->hostname }} ({{ __('imaging.agent_label') }} {{ $d->agent_version ?: '?' }})</option>@endforeach</select></x-ui.field>
                <div class="md:col-span-2"><x-ui.button type="submit" variant="secondary" icon="list-checks">Check these computers</x-ui.button></div>
            </form>
        </x-ui.card>
        </x-ui.step>

        @if ($review)
            @php $ok = $review->filter(fn ($r) => $r['blocker'] === null); @endphp
            <x-ui.step :number="2" :state="($ok->isNotEmpty() && ! $blocker) ? 'done' : 'current'" title="Review">
            <x-ui.card icon="list-checks" :description="$ok->count().' of '.$review->count().' computer(s) can be re-imaged.'" flush>
                <div class="ds-table-wrap"><table class="ds-table" data-imaging-review>
                    <thead><tr><th>Computer</th><th>Check</th><th>Driver pack</th></tr></thead>
                    <tbody>
                    @foreach ($review as $r)
                        <tr data-review-device="{{ $r['device']->id }}" data-ok="{{ $r['blocker'] === null ? '1' : '0' }}">
                            <td><strong translate="no">{{ $r['device']->hostname }}</strong></td>
                            <td>@if ($r['blocker'] === null)<x-ui.badge tone="success">ready</x-ui.badge>@else<x-ui.badge tone="danger">skipped</x-ui.badge><div class="text-xs text-rose-700">{{ $r['blocker'] }}</div>@endif</td>
                            <td class="text-xs">@if ($r['pack'])<span translate="no">{{ $r['pack']->label }}</span>@else none (Windows drivers only) @endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </x-ui.card>
            </x-ui.step>

            @if ($ok->isNotEmpty() && ! $blocker)
                <x-ui.step :number="3" state="current" title="Confirm">
                <x-ui.card class="border-red-300" icon="triangle-alert">
                    <form method="POST" action="{{ route('admin.imaging.deploy.store', $version) }}" class="grid gap-3 md:grid-cols-2" data-imaging-confirm>@csrf
                        @foreach ($ok as $r)<input type="hidden" name="device_ids[]" value="{{ $r['device']->id }}">@endforeach
                        <x-ui.field label="Reason (kept in the audit log)" for="c-reason"><input id="c-reason" class="ds-input" name="reason" required minlength="5" maxlength="500" value="{{ old('reason') }}" placeholder="New term image for lab 2"></x-ui.field>
                        <x-ui.field label="Start (optional)" for="c-when" help="Empty: as soon as the image is downloaded. A time (server time, {{ config('app.timezone') }}): the image is downloaded now and the PC is re-imaged then."><input id="c-when" type="datetime-local" class="ds-input" name="scheduled_at" value="{{ old('scheduled_at') }}"></x-ui.field>
                        <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="pilot" value="1" @checked(old('pilot', ! $version->pilotPassed()))> Pilot: these computers count toward the {{ $version->pilot_required }} pilot computer(s) of this version ({{ $version->pilot_succeeded }} done). {{ $version->pilotPassed() ? '' : 'Required until the pilot passed.' }}</label>
                        <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="reinstall_engine" value="1" checked> Install the DMS protection engine again afterwards (needed to re-image them again).</label>
                        <x-ui.field label="Type REIMAGE to confirm" for="c-confirm"><input id="c-confirm" class="ds-input" name="confirm" required autocomplete="off" placeholder="REIMAGE"></x-ui.field>
                        <div class="md:col-span-2"><x-ui.button type="submit" variant="danger" icon="triangle-alert">Re-image {{ $ok->count() }} computer(s)</x-ui.button></div>
                    </form>
                </x-ui.card>
                </x-ui.step>
            @endif
        @endif
        </ol>
        </div>
    </div>
</x-admin-layout>
