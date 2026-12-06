@use('App\Services\GroupPolicy\GpoRules')
@use('App\Services\GroupPolicy\OuTree')
<x-admin-layout title="Organisation" heading="Group Policy">
    @php
        $canWrite = $canManage && $capability->available;
        $defaultComputers = 'CN=Computers,'.$baseDn;
        $root = $tree->root();
        $unplaced = $tree->unplaced();
        $unplacedCount = array_sum(array_map('count', $unplaced));
        $isDc = fn (string $dn) => GpoRules::isDomainControllersOu($dn, $baseDn);
        // Where a computer can be put: the default Computers container or any OU except Domain Controllers.
        $computerTargets = [$defaultComputers => 'Computers (default container, no OU)'];
        foreach ($tree->ordered() as $k) {
            $oc = $tree->container($k);
            if ($oc->type === 'ou' && ! $isDc($oc->dn)) {
                $computerTargets[$oc->dn] = str_repeat('— ', max(0, $oc->depth - 1)).$oc->name;
            }
        }
        $device = fn (string $host) => $devices[strtoupper($host)] ?? null;
    @endphp
    <div class="space-y-5" data-gpo-containers>
        @include('admin.group-policy.partials.subnav', ['title' => 'Organisation', 'description' => 'Your domain\'s OUs, the PCs in each one and the GPOs that apply to them', 'icon' => 'network'])

        @include('admin.group-policy.partials.organisation-styles')

        @if ($root === null)
            <x-ui.card><x-ui.empty icon="network" title="No containers found" text="DMS could not read the domain's OUs." /></x-ui.card>
        @else
        <div class="ou-layout">
            {{-- The tree --}}
            <section class="ds-card ou-tree-card" aria-label="OUs">
                <div class="ou-tree-head">
                    <div class="ou-tree-search">
                        <x-icon name="search" :size="16" />
                        <input type="search" class="ds-input" placeholder="Find an OU" aria-label="Find an OU" data-ou-search>
                    </div>
                    <div class="ou-tree-tools">
                        <button type="button" class="ds-btn ds-btn--ghost ds-btn--sm" data-ou-expand="1">Expand all</button>
                        <button type="button" class="ds-btn ds-btn--ghost ds-btn--sm" data-ou-expand="0">Collapse all</button>
                    </div>
                </div>
                <nav class="ou-tree" aria-label="OU tree">
                    <ul class="ou-children ou-children--root">
                        @include('admin.group-policy.partials.ou-node', ['key' => $root])
                    </ul>
                    <p class="ou-tree-none" data-ou-none hidden>No OU matches.</p>
                </nav>
                @if ($unplacedCount > 0)
                    <a href="{{ route('admin.gpo.containers', ['ou' => 'unplaced']) }}" @class(['ou-unplaced', 'is-selected' => $selected === 'unplaced']) data-ou-unplaced>
                        <x-icon name="monitor" :size="16" />
                        <span>Computers in no OU</span>
                        <span class="ou-chip">{{ $unplacedCount }}</span>
                    </a>
                @endif
            </section>

            {{-- The selected container --}}
            <div class="ou-detail space-y-4">
            @if ($selected === 'unplaced')
                <x-ui.card title="Computers in no OU" icon="monitor" description="These computers get only the GPOs linked to the whole domain. Put each one in an OU so it gets that OU's GPOs too." data-gpo-unplaced>
                    @include('admin.group-policy.partials.organisation-computers', ['hosts' => array_merge(...array_values($unplaced)), 'here' => null])
                </x-ui.card>
            @else
                @php
                    $c = $tree->container($selected);
                    $isRoot = $c->type === 'domain';
                    $isDcOu = $isDc($c->dn);
                    $isProtected = in_array(OuTree::key($c->dn), $protectedOus, true);
                    $sensitive = $isRoot || $isDcOu;
                    $hereHosts = $tree->computers($selected);
                    $kids = $tree->children($selected);
                    $effective = $tree->effectiveLinks($selected);
                    $linkedGuids = array_filter(array_map(fn ($l) => $l->guid, $c->links));
                    $path = $tree->path($selected);
                    $parentDn = OuTree::parentDn($c->dn);
                @endphp

                {{-- Header: where it is, what it is, what can be done with it --}}
                <section class="ds-card ou-head" data-gpo-container="{{ $c->dn }}">
                    <nav class="ou-crumbs" aria-label="Path">
                        @foreach ($path as $p)
                            @if (! $loop->last)<a href="{{ route('admin.gpo.containers', ['ou' => $p->dn]) }}" translate="no">{{ $p->name }}</a><x-icon name="chevron-right" :size="14" />@else<span aria-current="location" translate="no">{{ $p->name }}</span>@endif
                        @endforeach
                    </nav>
                    <div class="ou-head-main">
                        <span class="ou-head-icon"><x-icon :name="$isRoot ? 'server' : 'folder-open'" :size="24" /></span>
                        <div class="min-w-0">
                            <h2 class="ou-head-title" translate="no">{{ $c->name }}</h2>
                            <p class="ou-head-dn"><code>{{ $c->dn }}</code></p>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-ui.badge :tone="$isRoot ? 'info' : 'neutral'" :icon="$isRoot ? 'server' : 'folder'" :label="$isRoot ? 'Whole domain' : 'OU'" />
                        @if ($c->blocksInheritance)<x-ui.badge tone="warning" icon="shield-off" label="Blocks inheritance" />@endif
                        @if ($isDcOu)<x-ui.badge tone="neutral" label="Domain controllers" />@endif
                        @if ($isProtected && ! $isDcOu)<x-ui.badge tone="neutral" icon="lock" label="Used by DMS" />@endif
                    </div>
                    <div class="ou-stats">
                        <div class="ou-stat"><span class="ou-stat-value">{{ $isRoot ? count($computers) : count($hereHosts) }}</span><span class="ou-stat-label">{{ $isRoot ? 'Computers in the domain' : 'PCs in this OU' }}</span></div>
                        @if (! $isRoot)<div class="ou-stat"><span class="ou-stat-value">{{ $tree->total($selected) - count($hereHosts) }}</span><span class="ou-stat-label">PCs in the OUs inside</span></div>@endif
                        <div class="ou-stat"><span class="ou-stat-value">{{ count($c->links) }}</span><span class="ou-stat-label">GPOs linked here</span></div>
                        <div class="ou-stat"><span class="ou-stat-value">{{ count($effective) }}</span><span class="ou-stat-label">GPOs that apply</span></div>
                        <div class="ou-stat"><span class="ou-stat-value">{{ count($kids) }}</span><span class="ou-stat-label">OUs inside</span></div>
                    </div>
                    @if ($canManage)
                        <div class="ou-actions">
                            @if ($canWrite && ! $isRoot && ! $isProtected && ! $isDcOu)
                                <details class="ou-pop">
                                    <summary class="ds-btn ds-btn--secondary ds-btn--sm"><x-icon name="pencil" :size="16" /><span>Rename</span></summary>
                                    <form method="POST" action="{{ route('admin.gpo.containers.ou.rename') }}" class="ou-pop-body" data-gpo-ou-rename>@csrf
                                        <input type="hidden" name="dn" value="{{ $c->dn }}">
                                        <x-ui.field label="New name" for="ou-rename"><input id="ou-rename" class="ds-input" name="name" required maxlength="64" value="{{ $c->name }}"></x-ui.field>
                                        <p class="ds-help">GPO links, computers and OUs inside stay with it.</p>
                                        <div><x-ui.button type="submit" variant="primary" size="sm">Rename</x-ui.button></div>
                                    </form>
                                </details>
                                <details class="ou-pop">
                                    <summary class="ds-btn ds-btn--secondary ds-btn--sm"><x-icon name="folder" :size="16" /><span>Move</span></summary>
                                    <form method="POST" action="{{ route('admin.gpo.containers.ou.move') }}" class="ou-pop-body" data-gpo-ou-move>@csrf
                                        <input type="hidden" name="dn" value="{{ $c->dn }}">
                                        <x-ui.field label="Put it inside" for="ou-move-to">
                                            <select id="ou-move-to" class="ds-select" name="parent_dn" required>
                                                @foreach ($tree->ordered() as $k)
                                                    @php $oc = $tree->container($k); @endphp
                                                    @continue($tree->within($k, $selected) || $isDc($oc->dn) || strcasecmp(OuTree::key($oc->dn), OuTree::key($parentDn)) === 0)
                                                    <option value="{{ $oc->dn }}" translate="no">{{ str_repeat('— ', $oc->depth) }}{{ $oc->name }}</option>
                                                @endforeach
                                            </select>
                                        </x-ui.field>
                                        <p class="ds-help">Everything inside moves with it. Its PCs then also get the GPOs of the new place above them.</p>
                                        <div><x-ui.button type="submit" variant="primary" size="sm">Move</x-ui.button></div>
                                    </form>
                                </details>
                            @endif
                            @if ($canWrite && ! $isRoot && ! ($isDcOu && ! $c->blocksInheritance))
                                <form method="POST" action="{{ route('admin.gpo.containers.inheritance') }}">@csrf<input type="hidden" name="dn" value="{{ $c->dn }}"><input type="hidden" name="block" value="{{ $c->blocksInheritance ? 0 : 1 }}"><x-ui.button type="submit" size="sm" icon="shield-off">{{ $c->blocksInheritance ? 'Stop blocking inheritance' : 'Block inheritance' }}</x-ui.button></form>
                            @endif
                            @foreach (['refresh' => ['Refresh Group Policy on PCs here', 'refresh-cw'], 'report' => ['Collect reports from PCs here', 'clipboard-list']] as $type => [$label, $icon])
                                <form method="POST" action="{{ route('admin.gpo.containers.jobs') }}">@csrf<input type="hidden" name="dn" value="{{ $c->dn }}"><input type="hidden" name="type" value="{{ $type }}"><x-ui.button type="submit" size="sm" variant="ghost" :icon="$icon">{{ $label }}</x-ui.button></form>
                            @endforeach
                            @if ($canWrite && ! $isRoot && ! $isProtected && ! $isDcOu)
                                @if ($tree->total($selected) === 0 && $kids === [])
                                    <form method="POST" action="{{ route('admin.gpo.containers.ou.destroy') }}" onsubmit="return confirm('Delete this OU? Only an empty OU can be deleted.')">@csrf<input type="hidden" name="dn" value="{{ $c->dn }}"><x-ui.button type="submit" size="sm" variant="ghost" icon="trash-2">Delete OU</x-ui.button></form>
                                @else
                                    <span class="ds-help">To delete this OU, first move out its PCs and OUs.</span>
                                @endif
                            @endif
                        </div>
                    @endif
                </section>

                <div class="ou-panels">
                    {{-- Computers --}}
                    <x-ui.card :title="$isRoot ? 'PCs' : 'PCs in this OU'" icon="monitor" :description="$isRoot ? 'PCs sit in OUs. Open an OU to see and add its PCs.' : 'A PC gets the GPOs of its OU and of every OU above it.'" data-gpo-container-computers>
                        @if ($isRoot)
                            <ul class="ou-summary">
                                @foreach ($kids as $k)
                                    @php $kc = $tree->container($k); @endphp
                                    <li><a href="{{ route('admin.gpo.containers', ['ou' => $kc->dn]) }}"><x-icon name="folder" :size="16" class="ou-folder" /><span translate="no">{{ $kc->name }}</span></a><span class="ou-chip"><x-icon name="monitor" :size="12" />{{ $tree->total($k) }}</span></li>
                                @endforeach
                                @if ($unplacedCount > 0)
                                    <li><a href="{{ route('admin.gpo.containers', ['ou' => 'unplaced']) }}"><x-icon name="monitor" :size="16" /><span>Computers in no OU</span></a><span class="ou-chip">{{ $unplacedCount }}</span></li>
                                @endif
                            </ul>
                        @else
                            @include('admin.group-policy.partials.organisation-computers', ['hosts' => $hereHosts, 'here' => $c->dn])
                            @if ($canWrite && ! $isDcOu)
                                @php $elsewhere = array_filter($computers, fn ($where, $host) => strcasecmp(OuTree::key($where), $selected) !== 0 && ! $isDc($where), ARRAY_FILTER_USE_BOTH); @endphp
                                <details class="ou-add" @if ($hereHosts === [] && $elsewhere !== []) open @endif>
                                    <summary class="ds-btn ds-btn--primary ds-btn--sm"><x-icon name="plus" :size="16" /><span>Add PCs to this OU</span></summary>
                                    @if ($elsewhere === [])
                                        <p class="ds-help mt-3">Every computer in the domain is already here. A new PC shows up here once it joins the domain.</p>
                                    @else
                                        <form method="POST" action="{{ route('admin.gpo.containers.computers.move') }}" class="ou-add-body" data-gpo-computer-move data-ou-pick>@csrf
                                            <input type="hidden" name="target_dn" value="{{ $c->dn }}">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <input type="search" class="ds-input ou-pick-filter" placeholder="Find a PC" aria-label="Find a PC" data-ou-pick-filter>
                                                <button type="button" class="ds-btn ds-btn--ghost ds-btn--sm" data-ou-pick-all>Tick all shown</button>
                                            </div>
                                            <ul class="ou-pick">
                                                @foreach ($elsewhere as $host => $where)
                                                    @php $d = $device($host); @endphp
                                                    <li data-ou-pick-item="{{ mb_strtolower($host.' '.$where) }}">
                                                        <label>
                                                            <input type="checkbox" name="computers[]" value="{{ $host }}">
                                                            <span class="ou-pc" translate="no">{{ $host }}</span>
                                                            <span class="ou-pc-where"><span>now in</span> <span translate="no">{{ GpoRules::squash($where) === GpoRules::squash($defaultComputers) ? 'Computers' : \Illuminate\Support\Str::after(\Illuminate\Support\Str::before($where, ','), '=') }}</span></span>
                                                            @if ($d && $d->last_seen_at && $d->last_seen_at->gt($onlineSince))<x-ui.badge tone="success" label="Online" />@endif
                                                        </label>
                                                    </li>
                                                @endforeach
                                            </ul>
                                            <p class="ds-help">At most {{ $bulkComputers }} at once. Each PC gets this OU's GPOs at its next Group Policy refresh.</p>
                                            <div><x-ui.button type="submit" variant="primary" size="sm" icon="plus">Add the ticked PCs</x-ui.button></div>
                                        </form>
                                    @endif
                                </details>
                            @endif
                        @endif
                    </x-ui.card>

                    {{-- Group Policy --}}
                    <x-ui.card title="Group Policy" icon="scroll-text" description="Linked here: the GPOs this OU holds. That apply: everything a PC here gets, from here and from above.">
                        <h3 class="ds-section-title">Linked here</h3>
                        @if ($c->links === [])
                            <p class="text-sm text-slate-500 mt-2">No GPO linked here.</p>
                        @else
                            <ol class="ou-gpos">
                                @foreach ($c->links as $l)
                                    @php $g = $l->guid ? ($gpos[$l->guid] ?? null) : null; @endphp
                                    <li data-gpo-container-link="{{ $l->guid }}">
                                        <span class="ou-order" title="Link order: 1 wins over the others here">{{ $l->order }}</span>
                                        <div class="min-w-0 flex-1">
                                            @if ($g)<a class="ou-gpo-name" translate="no" href="{{ route('admin.gpo.show', trim($l->guid, '{}')) }}">{{ $g->name }}</a>@else<code>{{ $l->guid ?? $l->gpoDn }}</code> <x-ui.badge tone="danger" label="GPO missing" />@endif
                                            <div class="flex flex-wrap gap-1 mt-1">
                                                @if ($l->enforced())<x-ui.badge tone="info" icon="lock" label="Enforced" />@endif
                                                @if ($l->disabled())<x-ui.badge tone="neutral" label="Turned off" />@endif
                                            </div>
                                        </div>
                                        @if ($canWrite && $l->guid)
                                            <div class="ou-gpo-tools">
                                                @foreach (['up' => ['Move up', $l->order === 1], 'down' => ['Move down', $l->order === count($c->links)]] as $dir => [$label, $off])
                                                    <form method="POST" action="{{ route('admin.gpo.links.move') }}">@csrf<input type="hidden" name="dn" value="{{ $c->dn }}"><input type="hidden" name="guid" value="{{ $l->guid }}"><input type="hidden" name="direction" value="{{ $dir }}"><button type="submit" class="ds-btn ds-btn--ghost ds-btn--sm" @disabled($off) title="{{ $label }}">{{ $dir === 'up' ? '↑' : '↓' }}<span class="ou-sr">{{ $label }}</span></button></form>
                                                @endforeach
                                                @foreach (['enforced' => [$l->enforced() ? 'Stop enforcing' : 'Enforce'], 'disabled' => [$l->disabled() ? 'Turn on' : 'Turn off']] as $flag => [$label])
                                                    <form method="POST" action="{{ route('admin.gpo.links.update') }}" @if ($sensitive) onsubmit="return confirm('This changes a link on {{ $isRoot ? 'the whole domain' : 'the Domain Controllers OU' }}. Continue?')" @endif>@csrf
                                                        <input type="hidden" name="dn" value="{{ $c->dn }}"><input type="hidden" name="guid" value="{{ $l->guid }}">
                                                        <input type="hidden" name="enforced" value="{{ ($flag === 'enforced' ? ! $l->enforced() : $l->enforced()) ? 1 : 0 }}">
                                                        <input type="hidden" name="disabled" value="{{ ($flag === 'disabled' ? ! $l->disabled() : $l->disabled()) ? 1 : 0 }}">
                                                        @if ($sensitive)<input type="hidden" name="confirm_sensitive" value="1">@endif
                                                        <x-ui.button type="submit" size="sm" variant="ghost">{{ $label }}</x-ui.button>
                                                    </form>
                                                @endforeach
                                                <form method="POST" action="{{ route('admin.gpo.links.destroy') }}" onsubmit="return confirm('Remove this link? PCs here stop applying the GPO at their next refresh.')">@csrf
                                                    <input type="hidden" name="dn" value="{{ $c->dn }}"><input type="hidden" name="guid" value="{{ $l->guid }}">
                                                    @if ($sensitive)<input type="hidden" name="confirm_sensitive" value="1">@endif
                                                    <x-ui.button type="submit" size="sm" variant="ghost" icon="trash-2">Unlink</x-ui.button>
                                                </form>
                                            </div>
                                        @endif
                                    </li>
                                @endforeach
                            </ol>
                        @endif

                        @if ($canWrite)
                            <div class="ou-gpo-add">
                                @php $linkable = array_filter($gpos, fn ($g) => ! in_array($g->guid, $linkedGuids, true)); @endphp
                                @if ($linkable !== [])
                                    <form method="POST" action="{{ route('admin.gpo.links.store') }}" class="ou-inline-form" data-gpo-link-here>@csrf
                                        <input type="hidden" name="dn" value="{{ $c->dn }}">
                                        <x-ui.field label="Link a GPO here" for="link-gpo">
                                            <select id="link-gpo" class="ds-select" name="guid" required>@foreach ($linkable as $g)<option value="{{ $g->guid }}" translate="no">{{ $g->name }}</option>@endforeach</select>
                                        </x-ui.field>
                                        <label class="text-xs"><input type="checkbox" name="enforced" value="1"> Enforced</label>
                                        @if ($sensitive)<label class="text-xs"><input type="checkbox" name="confirm_sensitive" value="1" required> I understand this affects {{ $isRoot ? 'every computer in the domain' : 'every domain controller' }}</label>@endif
                                        <x-ui.button type="submit" size="sm" icon="link">Link</x-ui.button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ route('admin.gpo.containers.gpos.store') }}" class="ou-inline-form" data-gpo-create-here>@csrf
                                    <input type="hidden" name="dn" value="{{ $c->dn }}">
                                    <x-ui.field label="Or make a new GPO for this OU" for="new-gpo"><input id="new-gpo" class="ds-input" name="name" required maxlength="200" placeholder="Name of the new GPO"></x-ui.field>
                                    @if ($sensitive)<label class="text-xs"><input type="checkbox" name="confirm_sensitive" value="1" required> I understand this affects {{ $isRoot ? 'every computer in the domain' : 'every domain controller' }}</label>@endif
                                    <x-ui.button type="submit" size="sm" variant="primary" icon="plus">Create and link</x-ui.button>
                                </form>
                            </div>
                        @endif

                        <h3 class="ds-section-title ou-section-gap">That apply to PCs here</h3>
                        @if ($effective === [])
                            <p class="text-sm text-slate-500 mt-2">No GPO reaches this OU.</p>
                        @else
                            <ol class="ou-effective" data-gpo-effective>
                                @foreach ($effective as $i => $e)
                                    @php $g = $e['link']->guid ? ($gpos[$e['link']->guid] ?? null) : null; @endphp
                                    <li>
                                        <span class="ou-order" title="Precedence: 1 wins when two GPOs set the same thing">{{ $i + 1 }}</span>
                                        <div class="min-w-0 flex-1">
                                            @if ($g)<a class="ou-gpo-name" translate="no" href="{{ route('admin.gpo.show', trim($e['link']->guid, '{}')) }}">{{ $g->name }}</a>@else<code>{{ $e['link']->guid ?? $e['link']->gpoDn }}</code>@endif
                                            <span class="ou-from">@if ($e['inherited'])from <a href="{{ route('admin.gpo.containers', ['ou' => $e['container']->dn]) }}" translate="no">{{ $e['container']->name }}</a>@else linked here @endif</span>
                                        </div>
                                        @if ($e['link']->enforced())<x-ui.badge tone="info" icon="lock" label="Enforced" />@endif
                                    </li>
                                @endforeach
                            </ol>
                            <p class="ds-help mt-2">Precedence 1 wins when two GPOs set the same thing. Enforced links win over everything below them and also pass an OU that blocks inheritance.</p>
                        @endif
                    </x-ui.card>

                    {{-- OUs inside --}}
                    <x-ui.card title="OUs inside" icon="folder" :description="$isRoot ? 'The top-level OUs of the domain, for example one per faculty, lab or department.' : 'OUs inside get this OU\'s GPOs too, unless they block inheritance.'">
                        @if ($kids === [])
                            <p class="text-sm text-slate-500">No OUs inside.</p>
                        @else
                            <ul class="ou-summary">
                                @foreach ($kids as $k)
                                    @php $kc = $tree->container($k); @endphp
                                    <li><a href="{{ route('admin.gpo.containers', ['ou' => $kc->dn]) }}"><x-icon name="folder" :size="16" class="ou-folder" /><span translate="no">{{ $kc->name }}</span></a>
                                        <span class="flex gap-1">@if ($tree->total($k) > 0)<span class="ou-chip" title="PCs here and in the OUs inside"><x-icon name="monitor" :size="12" />{{ $tree->total($k) }}</span>@endif @if ($kc->links !== [])<span class="ou-chip" title="GPOs linked here"><x-icon name="scroll-text" :size="12" />{{ count($kc->links) }}</span>@endif</span></li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($canWrite && ! $isDcOu)
                            <form method="POST" action="{{ route('admin.gpo.containers.ou.store') }}" class="ou-inline-form mt-4" data-gpo-ou-create>@csrf
                                <input type="hidden" name="parent_dn" value="{{ $c->dn }}">
                                <x-ui.field :label="$isRoot ? 'New top-level OU' : 'New OU inside this one'" for="ou-name"><input id="ou-name" class="ds-input" name="name" required maxlength="64" placeholder="Engineering Lab"></x-ui.field>
                                <x-ui.button type="submit" size="sm" variant="primary" icon="folder-plus">Create OU</x-ui.button>
                            </form>
                            <details class="ou-add mt-3">
                                <summary class="ds-btn ds-btn--ghost ds-btn--sm"><x-icon name="folder-plus" :size="16" /><span>Create several OUs at once</span></summary>
                                <form method="POST" action="{{ route('admin.gpo.containers.ou.many') }}" class="ou-add-body" data-gpo-ou-many>@csrf
                                    <input type="hidden" name="parent_dn" value="{{ $c->dn }}">
                                    <x-ui.field label="One OU per line; indent an OU to put it inside the one above" for="ou-many">
                                        <textarea id="ou-many" class="ds-textarea ou-outline" name="names" rows="15" required data-ou-outline>{{ old('names') }}</textarea>
                                    </x-ui.field>
                                    <p class="ds-help">They are created inside the OU open on the right. OUs that already exist are kept. A copied list works too: bullets and "(OU)" are ignored.</p>
                                    <div class="flex flex-wrap gap-2">
                                        <button type="button" class="ds-btn ds-btn--ghost ds-btn--sm" data-ou-example>Use the university example</button>
                                        <x-ui.button type="submit" size="sm" variant="primary" icon="folder-plus">Create these OUs</x-ui.button>
                                    </div>
                                </form>
                            </details>
                        @endif
                    </x-ui.card>
                </div>
            @endif
            </div>
        </div>
        @endif

        <x-ui.alert tone="info">A PC applies the GPOs linked to the domain, then to each OU above it, then to its own OU; the last one wins. Within one container, link order 1 wins. "Blocks inheritance" stops GPOs from above, except enforced links.</x-ui.alert>
    </div>

    <script type="text/plain" id="ou-example">Computer Laboratories
    Engineering Lab
    Computer Science Lab
    Architecture Lab
    General Lab
Staff
    Academic Staff
    Administrative Staff
Students
    Undergraduate
    Postgraduate
Computer Center
    Network Team
    Technical Support</script>
    @include('admin.group-policy.partials.organisation-script')
</x-admin-layout>
