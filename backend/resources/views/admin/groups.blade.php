<x-admin-layout title="Groups" heading="Device Groups">
    @php
        $memberCounts = $memberCounts ?? collect();
        $policyCounts = $policyCounts ?? collect();
        $packageCounts = $packageCounts ?? collect();

        $groupRows = collect($groups->items())->map(function ($group) use ($memberCounts, $policyCounts, $packageCounts) {
            return [
                'model' => $group,
                'members' => (int) ($memberCounts[$group->id] ?? 0),
                'policies' => (int) ($policyCounts[$group->id] ?? 0),
                'packages' => (int) ($packageCounts[$group->id] ?? 0),
            ];
        });
    @endphp
<div class="space-y-4">
        <x-ui.page-header title="Groups" description="Organize devices into groups" help="Organize devices into groups. Open a group to manage its members, policies and packages." icon="users">
            <x-ui.button variant="primary" icon="plus" :href="route('admin.groups.create-page')">Create Group</x-ui.button>
        </x-ui.page-header>

        @if($groupRows->isNotEmpty())
            <section class="ds-stats" aria-label="Group summary">
                <x-ui.stat label="Groups" :value="$groups->total()" icon="users" hint="In your organization" />
                <x-ui.stat label="Members" :value="$groupRows->sum('members')" icon="monitor" hint="Devices on this page" />
                <x-ui.stat label="Policies" :value="$groupRows->sum('policies')" icon="shield-check" hint="Assigned on this page" />
                <x-ui.stat label="Packages" :value="$groupRows->sum('packages')" icon="package" hint="Assigned on this page" />
            </section>

            <x-ui.card>
                <label for="groups-search" class="ds-label mb-1 block">Search groups</label>
                <input id="groups-search" type="text" placeholder="Search groups by name or description" class="ds-input" />
            </x-ui.card>
        @endif

        <section id="groups-grid" style="display:grid;gap:1rem;grid-template-columns:repeat(auto-fill,minmax(min(100%,19rem),1fr))">
            @forelse($groupRows as $entry)
                @php
                    $group = $entry['model'];
                    $members = $entry['members'];
                    $policies = $entry['policies'];
                    $packages = $entry['packages'];
                    $description = \Illuminate\Support\Str::limit($group->description ?: 'No description provided.', 52);
                    $searchText = strtolower(trim($group->name.' '.($group->description ?? '')));
                @endphp

                <article class="ds-card" data-group-card data-search="{{ $searchText }}">
                    <div class="ds-card__body" style="display:flex;flex-direction:column;gap:0.85rem;height:100%">
                        <div class="min-w-0">
                            <h2 class="ds-card__title"><x-icon name="users" :size="16" /><a href="{{ route('admin.groups.show', $group->id) }}" style="color:inherit" translate="no">{{ $group->name }}</a></h2>
                            <p class="ds-card__desc">{{ $description }}</p>
                        </div>

                        <div class="flex flex-wrap gap-2">
                            <span class="ds-chip"><x-icon name="monitor" :size="14" /><span>Members</span> <strong translate="no">{{ $members }}</strong></span>
                            <span class="ds-chip"><x-icon name="shield-check" :size="14" /><span>Policies</span> <strong translate="no">{{ $policies }}</strong></span>
                            <span class="ds-chip"><x-icon name="package" :size="14" /><span>Packages</span> <strong translate="no">{{ $packages }}</strong></span>
                        </div>

                        <p class="ds-help"><x-icon name="clock" :size="14" /> Updated {{ $group->updated_at?->isoFormat('YYYY-MM-DD HH:mm') }}</p>

                        <div class="flex flex-wrap gap-2" style="margin-top:auto">
                            <x-ui.button variant="primary" size="sm" icon="arrow-right" :href="route('admin.groups.show', $group->id)">Open Group</x-ui.button>
                            <form method="POST" action="{{ route('admin.groups.delete', $group->id) }}" data-confirm-message="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('Delete group "'.$group->name.'"? Members will be detached and cleanup jobs will be queued.', app()->getLocale())['text'] }}">
                                @csrf
                                @method('DELETE')
                                <x-ui.button type="submit" variant="danger" size="sm" icon="trash-2">Delete</x-ui.button>
                            </form>
                        </div>
                    </div>
                </article>
            @empty
                <x-ui.card style="grid-column:1/-1">
                    <x-ui.empty icon="users" title="No groups found" text="Your group catalog is empty. Create a structured rollout ring, department cohort, or policy target set to start organizing devices at scale.">
                        <x-ui.button variant="primary" icon="plus" :href="route('admin.groups.create-page')">Create First Group</x-ui.button>
                    </x-ui.empty>
                </x-ui.card>
            @endforelse
        </section>

        <div id="groups-empty-state" class="hidden" style="display: none">
            <x-ui.card>
                <x-ui.empty icon="search" title="No groups match your search" text="Try a different keyword or clear the search box to see the full group catalog again." />
            </x-ui.card>
        </div>

        @if($groups->hasPages())
            <div>
                {{ $groups->links() }}
            </div>
        @endif
    </div>

    <script>
        (function () {
            const searchInput = document.getElementById('groups-search');
            const cards = Array.from(document.querySelectorAll('[data-group-card]'));
            const emptyState = document.getElementById('groups-empty-state');

            function applySearch() {
                const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
                let visible = 0;

                cards.forEach(function (card) {
                    const haystack = card.getAttribute('data-search') || '';
                    const show = q === '' || haystack.includes(q);
                    // An inline style: the card's own display:flex rule beats the "hidden" class.
                    card.style.display = show ? '' : 'none';
                    if (show) visible++;
                });

                if (emptyState) {
                    emptyState.classList.toggle('hidden', visible !== 0);
                    emptyState.style.display = visible !== 0 ? 'none' : '';
                }
            }

            if (searchInput) {
                searchInput.addEventListener('input', applySearch);
            }
        })();
    </script>
</x-admin-layout>
