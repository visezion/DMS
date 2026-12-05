<x-admin-layout title="Group Policy" heading="Group Policy">
    @php $canWrite = $canManage && $capability->available; @endphp
    <div class="space-y-5" data-gpo-index>
        @include('admin.group-policy.partials.subnav', ['title' => 'Group Policy', 'description' => 'Samba AD Group Policy objects'])

        <div class="grid gap-3 md:grid-cols-4">
            <x-ui.stat label="Group Policy objects" :value="count($gpos)" icon="scroll-text" />
            <x-ui.stat label="Linked" :value="count(array_filter($gpos, fn ($g) => ($linkCounts[$g->guid] ?? 0) > 0))" icon="network" />
            <x-ui.stat label="PCs reporting" :value="\App\Models\GroupPolicy\GpoDeviceReport::query()->count()" icon="monitor" />
            <x-ui.stat label="Conflicts with DMS policies" :value="array_sum($conflicts)" :tone="array_sum($conflicts) > 0 ? 'warning' : null" icon="triangle-alert" />
        </div>

        <x-ui.card title="Group Policy objects" description="Every GPO in the domain. Open one to see and change its settings, links and the PCs that applied it." flush>
            @if ($gpos === [])
                <x-ui.empty icon="scroll-text" title="No Group Policy objects found" text="The domain has none yet, or DMS could not read them." />
            @else
                <div class="ds-table-wrap">
                    <table class="ds-table" data-gpo-table>
                        <thead><tr><th>Name</th><th>Status</th><th>Version (computer / user)</th><th>Links</th><th>Applied on</th><th>Changed</th><th></th></tr></thead>
                        <tbody>
                        @foreach ($gpos as $gpo)
                            <tr data-gpo-row="{{ $gpo->guid }}">
                                <td>
                                    <a class="font-medium underline" href="{{ route('admin.gpo.show', trim($gpo->guid, '{}')) }}">{{ $gpo->name }}</a>
                                    @if ($gpo->isProtected())<x-ui.badge tone="neutral" label="Built in" />@endif
                                    @if (($conflicts[$gpo->guid] ?? 0) > 0)<x-ui.badge tone="warning" icon="triangle-alert" :label="$conflicts[$gpo->guid].' conflict(s)'" />@endif
                                    @if (isset($cached[$gpo->guid]) && (int) $cached[$gpo->guid] !== $gpo->versionNumber)<x-ui.badge tone="info" label="Changed outside DMS" />@endif
                                    <div class="text-xs text-slate-500"><code>{{ $gpo->guid }}</code></div>
                                </td>
                                <td>
                                    @if ($gpo->computerEnabled() && $gpo->userEnabled())<x-ui.badge tone="success" label="On" />
                                    @elseif (! $gpo->computerEnabled() && ! $gpo->userEnabled())<x-ui.badge tone="neutral" label="Off" />
                                    @else<x-ui.badge tone="info" :label="$gpo->computerEnabled() ? 'User part off' : 'Computer part off'" />@endif
                                </td>
                                <td>{{ $gpo->computerVersion() }} / {{ $gpo->userVersion() }}</td>
                                <td>{{ $linkCounts[$gpo->guid] ?? 0 }}</td>
                                <td>{{ (int) ($applied[$gpo->guid] ?? 0) }} PC(s)</td>
                                <td class="whitespace-nowrap">{{ $gpo->changed?->setTimezone(config('app.timezone'))->format('Y-m-d H:i') ?? '-' }}</td>
                                <td><x-ui.button size="sm" variant="ghost" :href="route('admin.gpo.show', trim($gpo->guid, '{}'))">Open</x-ui.button></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.card>

        @if ($canWrite)
            <x-ui.card title="Create a Group Policy object" icon="plus" description="It starts empty and linked nowhere, so it affects no PC until you link it to an OU.">
                <form method="POST" action="{{ route('admin.gpo.store') }}" class="flex flex-wrap items-end gap-3" data-gpo-create>@csrf
                    <x-ui.field label="Name" for="gpo-name"><input id="gpo-name" class="ds-input" name="name" required maxlength="200" value="{{ old('name') }}" placeholder="Students - Lab lockdown"></x-ui.field>
                    <x-ui.button type="submit" variant="primary" icon="plus">Create</x-ui.button>
                </form>
            </x-ui.card>
        @endif
    </div>
</x-admin-layout>
