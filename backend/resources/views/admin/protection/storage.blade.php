@php
    use App\Support\Protection\ProtectionFormat;

    $spaceTone = fn (?string $status) => match ($status) { 'attached' => 'emerald', 'detached' => 'amber', 'missing', 'error' => 'rose', default => 'slate' };
@endphp
<x-protection.page title="Saved-data space" description="Space for users' files" help="Space that keeps users' files across restarts on PCs whose other drives are restored. Shows what PCs report.">
    @php
        $muSp = collect($spaces->items());
        $muBad = $muSp->filter(fn ($s) => in_array($s['status'] ?? null, ['missing', 'error', 'detached'], true))->count();
    @endphp
    @include('partials.modern-desk.protection-admin-strip', ['stats' => [
        ['label' => 'Reported spaces', 'value' => number_format($spaces->total())],
        ['label' => 'Attached', 'value' => number_format($muSp->where('status', 'attached')->count()), 'tone' => 'ok', 'hint' => 'On this page'],
        ['label' => 'Needs attention', 'value' => number_format($muBad), 'tone' => $muBad > 0 ? 'warn' : 'ok', 'hint' => 'Detached, missing or error'],
    ]])
    <section class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-950" data-persistent-notice>
        <p class="font-semibold">Persistent spaces work with the native kernel driver, on a thawed host volume.</p>
        <p class="mt-1">A persistent space is a fixed-size virtual disk (64 MiB to 1 TiB, up to 8 per volume) with a drive letter or hidden. Its contents survive restarts on a frozen volume. <strong>Creating or deleting a space changes the volume layout, so the host volume must be thawed</strong>: <span>a device whose volume is frozen refuses the change.</span> <span class="text-[11px] text-slate-400" translate="no">persistent_space_requires_thawed</span> <span>Thaw the device, change the spaces, then freeze again.</span> <span>The UWF provider does not support persistent spaces.</span> <span class="text-[11px] text-slate-400" translate="no">provider_unavailable</span> The engine also keeps its own <em>state space</em> (kind &quot;state&quot;) on a frozen system volume; it is listed here but you do not manage it.</p>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <form method="GET" action="{{ route('admin.protection.storage') }}" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <div>
                <label for="s-search" class="pr-label">Search label or device</label>
                <input id="s-search" type="text" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="100" class="pr-field">
            </div>
            <div>
                <label for="s-status" class="pr-label">Space status</label>
                <select id="s-status" name="space_status" class="pr-field">
                    <option value="">Any status</option>
                    @foreach (['attached', 'detached', 'missing', 'error'] as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? null) === $status)>{{ \App\Support\Protection\ProtectionFormat::humanize($status) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="s-group" class="pr-label">Group</label>
                <select id="s-group" name="group_id" class="pr-field">
                    <option value="">Any group</option>
                    @foreach ($groups as $group)
                        <option value="{{ $group->id }}" @selected(($filters['group_id'] ?? null) === $group->id)>{{ $group->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex items-end gap-2">
                <button type="submit" class="pr-btn pr-btn-primary">Apply filters</button>
                <a href="{{ route('admin.protection.storage') }}" class="pr-btn pr-btn-secondary">Clear</a>
            </div>
        </form>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <x-ui.section title="Reported persistent spaces" icon="hard-drive" />
            <p class="text-xs text-slate-500">@if ($spaces->total() > 0)Showing {{ $spaces->firstItem() }}-{{ $spaces->lastItem() }} of {{ number_format($spaces->total()) }}@else None reported @endif</p>
        </div>
        @if ($spaces->total() === 0)
            <x-protection.empty title="{{ $filters === [] ? 'No device reports a persistent space' : 'No persistent space matches these filters' }}">
                @if ($filters === [])No persistent space has been created yet (or no device reports one).@else Clear the filters to see every reported space.@endif
            </x-protection.empty>
        @else
            <div class="overflow-x-auto">
                <table class="pr-table min-w-[50rem]">
                    <thead><tr><th>Device</th><th>Device status</th><th>Label</th><th>Drive</th><th>Host volume</th><th>Size</th><th>Hidden</th><th>Space status</th><th>Last report</th></tr></thead>
                    <tbody>
                        @foreach ($spaces as $space)
                            <tr>
                                <td><a href="{{ route('admin.protection.devices.show', ['deviceId' => $space['device_id']]) }}" class="font-semibold text-slate-900 hover:underline">{{ $space['hostname'] }}</a></td>
                                <td><x-protection.status :status="$space['display_status']" /></td>
                                <td>{{ $space['label'] ?? ProtectionFormat::EMPTY }}@if (($space['kind'] ?? null) === 'state')<x-protection.badge class="ml-1">state</x-protection.badge>@endif</td>
                                <td class="pr-mono text-xs">{{ ! empty($space['drive_letter']) ? $space['drive_letter'] : ($space['hidden'] === true ? 'hidden' : ProtectionFormat::EMPTY) }}</td>
                                <td class="pr-mono text-xs">{{ $space['host_volume'] ?? ProtectionFormat::EMPTY }}</td>
                                <td>{{ ProtectionFormat::megabytes($space['size_mb']) }}</td>
                                <td>{{ $space['hidden'] === null ? ProtectionFormat::EMPTY : ($space['hidden'] ? 'Yes' : 'No') }}</td>
                                <td><x-protection.badge :tone="$spaceTone($space['status'])">{{ $space['status'] ?? 'unknown' }}</x-protection.badge></td>
                                <td><x-protection.time :value="$space['reported_at']" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $spaces->links('admin.protection.partials.pagination') }}</div>
        @endif
    </section>

    @if ($can['manage'])
        <section class="grid gap-5 xl:grid-cols-2">
            <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <x-ui.section title="Request a persistent space" icon="folder-plus" />
                <p class="mt-1 text-xs text-slate-500">Sends a configuration command with one persistent space. The host volume must be thawed (a frozen device refuses the change). You review the devices first and see how many have a frozen volume.</p>
                <form method="POST" action="{{ route('admin.protection.actions.start') }}" class="mt-3 space-y-3">
                    @csrf
                    <input type="hidden" name="op" value="configure_persistent">
                    <input type="hidden" name="ps_mode" value="set">
                    <input type="hidden" name="return_to" value="{{ url()->full() }}">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div><label for="ps-label" class="pr-label">Label</label><input id="ps-label" name="ps_label" type="text" maxlength="64" class="pr-field" required></div>
                        <div><label for="ps-letter" class="pr-label">Drive letter (optional, not C:)</label><input id="ps-letter" name="ps_drive_letter" type="text" maxlength="2" pattern="[A-Za-z]:" placeholder="D:" class="pr-field pr-mono"></div>
                        <div><label for="ps-size" class="pr-label">Size, MB (64-1048576)</label><input id="ps-size" name="ps_size_mb" type="number" min="64" max="1048576" class="pr-field"></div>
                        <label class="flex items-end gap-2 text-sm"><input type="checkbox" name="ps_hidden" value="1" class="rounded border-slate-300"> Hidden from users</label>
                    </div>
                    @include('admin.protection.partials.target-picker', ['pickerId' => 'ps-set', 'groups' => $groups])
                    <button type="submit" class="pr-btn pr-btn-caution">Review request</button>
                </form>
            </article>

            <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <x-ui.section title="Remove all persistent spaces" icon="triangle-alert" />
                <p class="mt-1 text-xs text-slate-500">Sends a configuration command with an empty list, which the engine accepts. Use it to clear spaces that were configured earlier.</p>
                <form method="POST" action="{{ route('admin.protection.actions.start') }}" class="mt-3 space-y-3">
                    @csrf
                    <input type="hidden" name="op" value="configure_persistent">
                    <input type="hidden" name="ps_mode" value="clear">
                    <input type="hidden" name="return_to" value="{{ url()->full() }}">
                    @include('admin.protection.partials.target-picker', ['pickerId' => 'ps-clear', 'groups' => $groups])
                    <button type="submit" class="pr-btn pr-btn-caution">Review removal</button>
                </form>
            </article>
        </section>
    @endif
</x-protection.page>
