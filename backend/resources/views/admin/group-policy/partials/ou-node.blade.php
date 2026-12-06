{{-- One container in the Organisation tree, with the OUs inside it (recursive). Needs $tree, $selected and $key. --}}
@php
    $c = $tree->container($key);
    $kids = $tree->children($key);
    $isSelected = $key === $selected;
    $total = $tree->total($key);
@endphp
<li class="ou-node" data-ou-node data-ou-name="{{ mb_strtolower($c->name) }}" @if ($kids !== []) data-ou-open="1" @endif>
    <div @class(['ou-row', 'is-selected' => $isSelected, 'is-on-path' => ! $isSelected && $selected !== 'unplaced' && $selected !== null && $tree->within($selected, $key)])>
        @if ($kids !== [])
            <button type="button" class="ou-toggle" data-ou-toggle aria-expanded="true" aria-label="Show or hide the OUs inside"><x-icon name="chevron-down" :size="16" /></button>
        @else
            <span class="ou-toggle" aria-hidden="true"></span>
        @endif
        <a href="{{ route('admin.gpo.containers', ['ou' => $c->dn]) }}" class="ou-link" data-ou-link="{{ $c->dn }}" @if ($isSelected) aria-current="page" @endif>
            <x-icon :name="$c->type === 'domain' ? 'server' : ($isSelected ? 'folder-open' : 'folder')" :size="16" class="{{ $c->type === 'domain' ? 'ou-folder ou-folder--domain' : 'ou-folder' }}" />
            <span class="ou-name" translate="no">{{ $c->name }}</span>
            @if ($c->blocksInheritance)<x-icon name="shield-off" :size="14" class="ou-flag" label="Blocks inheritance" />@endif
            <span class="ou-chips">
                @if ($total > 0)<span class="ou-chip" title="PCs here and in the OUs inside"><x-icon name="monitor" :size="12" />{{ $total }}</span>@endif
                @if ($c->links !== [])<span class="ou-chip" title="GPOs linked here"><x-icon name="scroll-text" :size="12" />{{ count($c->links) }}</span>@endif
            </span>
        </a>
    </div>
    @if ($kids !== [])
        <ul class="ou-children" data-ou-children>
            @foreach ($kids as $child)
                @include('admin.group-policy.partials.ou-node', ['key' => $child])
            @endforeach
        </ul>
    @endif
</li>
