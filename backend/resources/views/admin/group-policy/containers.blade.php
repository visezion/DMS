<x-admin-layout title="Where Group Policy applies" heading="Group Policy">
    @php $canWrite = $canManage && $capability->available; @endphp
    <div class="space-y-5" data-gpo-containers>
        @include('admin.group-policy.partials.subnav', ['title' => 'Where Group Policy applies', 'description' => 'The domain, its OUs and their links'])

        <x-ui.alert tone="info">A PC applies the GPOs linked to the domain, then to each OU above it, then to its own OU; the last one wins. Within one container, link order 1 wins. "Blocks inheritance" stops GPOs from above, except enforced links.</x-ui.alert>

        @php
            $computersIn = [];
            foreach ($computers as $host => $where) {
                $computersIn[strtolower(\App\Services\GroupPolicy\GpoRules::squash($where))][] = $host;
            }
            $defaultComputers = 'CN=Computers,'.$baseDn;
        @endphp
        @if ($canWrite)
            <div class="grid gap-4 md:grid-cols-2">
                <x-ui.card title="Create an OU" icon="plus" description="For example one OU per lab, so each lab gets its own GPOs.">
                    <form method="POST" action="{{ route('admin.gpo.containers.ou.store') }}" class="grid gap-3" data-gpo-ou-create>@csrf
                        <x-ui.field label="Inside" for="ou-parent"><select id="ou-parent" class="ds-select" name="parent_dn">@foreach ($containers as $c)<option value="{{ $c->dn }}">{{ str_repeat('— ', $c->depth) }}{{ $c->name }}</option>@endforeach</select></x-ui.field>
                        <x-ui.field label="Name" for="ou-name"><input id="ou-name" class="ds-input" name="name" required maxlength="64" placeholder="Lab 1"></x-ui.field>
                        <div><x-ui.button type="submit" variant="primary" icon="plus">Create</x-ui.button></div>
                    </form>
                </x-ui.card>
                <x-ui.card title="Move a computer" icon="monitor" description="A computer applies the GPOs of the OU its account is in. Domain controllers are never moved.">
                    <form method="POST" action="{{ route('admin.gpo.containers.computers.move') }}" class="grid gap-3" data-gpo-computer-move>@csrf
                        <x-ui.field label="Computer" for="mv-computer"><select id="mv-computer" class="ds-select" name="computer">@foreach ($computers as $host => $where)@continue(\App\Services\GroupPolicy\GpoRules::isDomainControllersOu($where, $baseDn))<option value="{{ $host }}">{{ $host }} (now in {{ \Illuminate\Support\Str::before($where, ',') }})</option>@endforeach</select></x-ui.field>
                        <x-ui.field label="Move to" for="mv-target"><select id="mv-target" class="ds-select" name="target_dn"><option value="{{ $defaultComputers }}">Computers (default container)</option>@foreach ($containers as $c)@continue($c->type !== 'ou' || \App\Services\GroupPolicy\GpoRules::isDomainControllersOu($c->dn, $baseDn))<option value="{{ $c->dn }}">{{ str_repeat('— ', $c->depth) }}{{ $c->name }}</option>@endforeach</select></x-ui.field>
                        <div><x-ui.button type="submit" variant="primary">Move</x-ui.button></div>
                    </form>
                </x-ui.card>
            </div>
        @endif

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
                @php $here = $computersIn[strtolower(\App\Services\GroupPolicy\GpoRules::squash($c->dn))] ?? []; @endphp
                @if ($here !== [])<p class="mt-2 text-xs text-slate-500" data-gpo-container-computers>Computers here: {{ implode(', ', $here) }}</p>@endif
                @if ($canManage)
                    <div class="mt-3 flex flex-wrap gap-2">
                        @if ($canWrite && $c->type === 'ou' && ! $isDcOu && $here === [])
                            <form method="POST" action="{{ route('admin.gpo.containers.ou.destroy') }}" onsubmit="return confirm('Delete this OU? Only an empty OU can be deleted.')">@csrf<input type="hidden" name="dn" value="{{ $c->dn }}"><x-ui.button type="submit" size="sm" variant="ghost" icon="trash-2">Delete OU</x-ui.button></form>
                        @endif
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
