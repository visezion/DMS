{{-- How real one GPO/DMS conflict is now ($c from GpoConflictDetector: scope, overlap). --}}
@switch($c['scope'] ?? 'unknown')
    @case('overlap')<x-ui.badge tone="danger" data-conflict-scope="overlap">On {{ $c['overlap'] }} PC(s) that get both</x-ui.badge>@break
    @case('no_overlap')<x-ui.badge tone="neutral" data-conflict-scope="no_overlap">Not on the same PCs today</x-ui.badge>@break
    @case('user')<x-ui.badge tone="warning" data-conflict-scope="user">User setting: depends on where the person's account is</x-ui.badge>@break
    @default<x-ui.badge tone="neutral" data-conflict-scope="unknown">The domain could not be read to compare PCs</x-ui.badge>
@endswitch
