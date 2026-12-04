<x-admin-layout title="Where Group Policy applies" heading="Group Policy">
    @php $canWrite = $canManage && $capability->available; @endphp
    <div class="space-y-5" data-gpo-containers>
        @include('admin.group-policy.partials.subnav', ['title' => 'Where Group Policy applies', 'description' => 'The domain, its OUs and their links'])

        <x-ui.alert tone="info">A PC applies the GPOs linked to the domain, then to each OU above it, then to its own OU; the last one wins. Within one container, link order 1 wins. "Blocks inheritance" stops GPOs from above, except enforced links.</x-ui.alert>

        @forelse ($containers as $c)
            @php $isDcOu = \App\Services\GroupPolicy\GpoRules::isDomainControllersOu($c->dn, $baseDn); @endphp
            <x-ui.card :title="str_repeat('— ', $c->depth).$c->name" :description="$c->dn" data-gpo-container="{{ $c->dn }}">
                <div class="flex flex-wrap items-center gap-2 mb-3">
                    <x-ui.badge :tone="$c->type === 'domain' ? 'info' : 'neutral'" :label="$c->type === 'domain' ? 'Whole domain' : 'OU'" />
                    @if ($c->blocksInheritance)<x-ui.badge tone="warning" label="Blocks inheritance" />@endif
                    @if ($isDcOu)<x-ui.badge tone="neutral" label="Domain controllers" />@endif
                </div>
                @if ($c->links === [])
                    <p class="text-sm text-slate-500">No GPO linked here.</p>
                @else
                    <ol class="ds-list">
                        @foreach ($c->links as $l)
                            <li data-gpo-container-link="{{ $l->guid }}">
                                <span class="text-xs text-slate-500">{{ $l->order }}.</span>
                                @if ($l->guid && isset($gpos[$l->guid]))<a class="underline" href="{{ route('admin.gpo.show', trim($l->guid, '{}')).'?tab=links' }}">{{ $gpos[$l->guid]->name }}</a>@else<code>{{ $l->guid ?? $l->gpoDn }}</code> <x-ui.badge tone="danger" label="GPO missing" />@endif
                                @if ($l->disabled())<x-ui.badge tone="neutral" label="Turned off" />@endif
                                @if ($l->enforced())<x-ui.badge tone="info" label="Enforced" />@endif
                            </li>
                        @endforeach
                    </ol>
                @endif
                @if ($canManage)
                    <div class="mt-3 flex flex-wrap gap-2">
                        @if ($canWrite && $c->type === 'ou' && ! ($isDcOu && ! $c->blocksInheritance))
                            <form method="POST" action="{{ route('admin.gpo.containers.inheritance') }}">@csrf<input type="hidden" name="dn" value="{{ $c->dn }}"><input type="hidden" name="block" value="{{ $c->blocksInheritance ? 0 : 1 }}"><x-ui.button type="submit" size="sm" variant="ghost">{{ $c->blocksInheritance ? 'Stop blocking inheritance' : 'Block inheritance' }}</x-ui.button></form>
                        @endif
                        @foreach (['report' => 'Collect reports from PCs here', 'refresh' => 'Refresh Group Policy on PCs here'] as $type => $label)
                            <form method="POST" action="{{ route('admin.gpo.containers.jobs') }}">@csrf<input type="hidden" name="dn" value="{{ $c->dn }}"><input type="hidden" name="type" value="{{ $type }}"><x-ui.button type="submit" size="sm" variant="ghost" icon="monitor">{{ $label }}</x-ui.button></form>
                        @endforeach
                    </div>
                @endif
            </x-ui.card>
        @empty
            <x-ui.empty icon="network" title="No containers found" text="DMS could not read the domain's OUs." />
        @endforelse
    </div>
</x-admin-layout>
