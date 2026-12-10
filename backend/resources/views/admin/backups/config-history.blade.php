<x-admin-layout title="Configuration history" heading="Configuration history">
    @php
        // A value as an admin reads it: nothing is "-", not PHP's NULL; lists and maps stay JSON.
        $showValue = fn ($v) => $v === null ? '-' : (is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
    @endphp
    <div class="space-y-5" data-config-history-page>
        <x-ui.page-header title="Configuration history" description="Versions of every setting" help="Every change to policies, protection policies, application control, agent policies and integration settings is kept as a version (secrets are never kept). Compare versions, and roll back by creating a new version from an old one." icon="history">
            <x-ui.button :href="route('admin.backups.index')" icon="hard-drive">Backups</x-ui.button>
        </x-ui.page-header>
        @if (session('status'))<x-ui.alert tone="success"><span data-rollback-status>{{ session('status') }}</span></x-ui.alert>@endif
        @if ($errors->any())<x-ui.alert tone="danger">@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif

        <p class="text-xs text-slate-600">Version numbers here count every saved change of a setting, so they can be higher than the number of policy versions shown on the Policies page.</p>

        <form method="get" class="flex gap-2 items-end">
            <x-ui.field label="Type"><select class="ds-select" name="type" onchange="this.form.submit()"><option value="">All</option>@foreach ($types as $k => $label)<option value="{{ $k }}" @selected($type === $k)>{{ $label }}</option>@endforeach</select></x-ui.field>
        </form>

        <div class="grid gap-5 lg:grid-cols-3">
            <x-ui.card title="Items" flush>
                <ul class="divide-y" data-config-entities>
                    @forelse ($entities as $e)
                        <li class="p-2"><a href="{{ route('admin.config-history.index', ['type' => $type, 'entity' => $e->entity_type.'|'.$e->entity_id]) }}"><span translate="no">{{ $e->label ?: $e->entity_id }}</span></a>
                            <div class="text-xs"><span>{{ $types[$e->entity_type] ?? $e->entity_type }}</span> · <span>v{{ $e->version }}</span> · <span>{{ $e->created_at->diffForHumans() }}</span></div></li>
                    @empty
                        <li class="p-3 text-sm">No versions recorded yet. They appear the next time a policy, agent policy or integration changes.</li>
                    @endforelse
                </ul>
            </x-ui.card>

            <div class="lg:col-span-2 space-y-5">
                @if ($selected)
                    <x-ui.card title="Versions" flush>
                        <p class="px-3 pt-2 text-sm font-medium" translate="no">{{ $selected->label }}</p>
                        <div class="ds-table-wrap"><table class="ds-table" data-config-versions><thead><tr><th>Version</th><th>When</th><th>Source</th><th>Note</th><th></th></tr></thead><tbody>
                        @foreach ($history as $v)
                            <tr><td>v{{ $v->version }}</td><td><span translate="no">{{ $v->created_at->locale(app()->getLocale())->isoFormat('LLL') }}</span></td><td>{{ $v->source }}</td><td class="text-xs">{{ $v->note }}</td>
                                <td class="whitespace-nowrap">
                                    <a href="{{ route('admin.config-history.index', ['type' => $type, 'entity' => $entity, 'from' => max(1, $v->version - 1), 'to' => $v->version]) }}">Diff to previous</a>
                                    @if ($canRollback && ! $loop->first)
                                        <form method="post" action="{{ route('admin.config-history.rollback', ['id' => $v->id]) }}" class="inline" onsubmit="return confirm('Create a new version from this one?')">@csrf @if (app(\App\Services\Backup\ConfigVersionService::class)->isLockdownRestore($v))<input type="password" name="confirm_password" required autocomplete="current-password" placeholder="Confirm with your password" aria-label="Confirm with your password" class="ds-input" data-rollback-password>@elseif ($v->entity_type === 'agent_policy')<input type="password" name="confirm_password" autocomplete="current-password" placeholder="Your password (needed to widen run_command)" aria-label="Confirm with your password" class="ds-input text-xs">@endif<x-ui.button size="sm" type="submit" data-rollback>Roll back to this version</x-ui.button></form>
                                    @endif
                                </td></tr>
                        @endforeach
                        </tbody></table></div>
                    </x-ui.card>
                    @if ($from && $to)
                        <x-ui.card title="Changes v{{ $from->version }} to v{{ $to->version }}" flush>
                            <div class="ds-table-wrap"><table class="ds-table" data-config-diff><thead><tr><th>Setting</th><th>Change</th><th>Before</th><th>After</th></tr></thead><tbody>
                            @forelse ($diff as $d)
                                <tr><td class="font-mono text-xs">{{ $d['path'] }}</td><td>{{ $d['change'] }}</td><td class="text-xs break-all" translate="no">{{ $showValue($d['old']) }}</td><td class="text-xs break-all" translate="no">{{ $showValue($d['new']) }}</td></tr>
                            @empty
                                <tr><td colspan="4">No differences.</td></tr>
                            @endforelse
                            </tbody></table></div>
                        </x-ui.card>
                    @endif
                @else
                    <x-ui.alert tone="info">Pick an item on the left to see its versions and compare them.</x-ui.alert>
                @endif
            </div>
        </div>
    </div>
</x-admin-layout>
