<x-admin-layout :title="$gpo?->name ?? 'Group Policy object'" heading="Group Policy">
    @php
        $canWrite = $canManage && $capability->available;
        $editable = $canWrite && $gpo !== null && ! $gpo->isProtected();
        $guidUrl = trim((string) $guid, '{}');
        $tabUrl = fn (string $t) => route('admin.gpo.show', $guidUrl).'?tab='.$t;
        $tabs = [];
        foreach (['settings' => 'Settings', 'links' => 'Links ('.count($links).')', 'status' => 'Status and name', 'filtering' => 'Filtering', 'history' => 'History', 'pcs' => 'PCs ('.$reports->pluck('device_id')->unique()->count().')'] as $key => $label) {
            $tabs[] = ['label' => $label, 'url' => $tabUrl($key), 'active' => $tab === $key];
        }
        $reasonLabels = ['security' => 'Not allowed for this computer or user (security filtering)', 'wmi_filter' => 'WMI filter did not match', 'disabled_gpo' => 'This part of the GPO is turned off', 'disabled_link' => 'Link turned off', 'inaccessible' => 'Could not be read (SYSVOL or permissions)', 'empty' => 'No settings for this part'];
    @endphp
    <div class="space-y-5" data-gpo-show="{{ $guid }}">
        @include('admin.group-policy.partials.subnav', ['title' => $gpo?->name ?? (string) $guid, 'description' => 'One Group Policy object'])
        @include('partials.modern-desk.gpo-show', ['gpo' => $gpo, 'links' => $links, 'tabs' => $tabs])

        @if ($gpo)
            <div class="grid gap-3 md:grid-cols-4" data-gl-classic>
                <x-ui.stat label="Computer part" :value="$gpo->computerEnabled() ? 'On' : 'Off'" :tone="$gpo->computerEnabled() ? 'success' : 'warning'" icon="monitor" />
                <x-ui.stat label="User part" :value="$gpo->userEnabled() ? 'On' : 'Off'" :tone="$gpo->userEnabled() ? 'success' : 'warning'" icon="user-round" />
                <x-ui.stat label="Version (computer / user)" :value="$gpo->computerVersion().' / '.$gpo->userVersion()" icon="hash" />
                <x-ui.stat label="Linked to" :value="count($links).' container(s)'" icon="network" />
            </div>
            @if ($gpo->isProtected())<x-ui.alert tone="info" data-gpo-protected>"{{ $gpo->name }}" is built into the domain. DMS shows it but does not change it; use GPMC for the rare changes it needs.</x-ui.alert>@endif
            @if ($gpo->otherSettings() !== [])<x-ui.alert tone="info">This GPO also holds {{ implode(', ', $gpo->otherSettings()) }}. DMS keeps them as they are and edits only registry-based settings.</x-ui.alert>@endif
        @endif

        <div data-gl-classic><x-ui.tabs label="GPO sections" :items="$tabs" /></div>

        @if ($tab === 'settings')
            @if ($conflicts !== [])
                <x-ui.alert tone="warning" data-gpo-conflicts>
                    <p><strong>Also set by a DMS policy.</strong> Windows applies Group Policy again about every 90 minutes and at every start, so two different values keep overwriting each other. Keep each setting in one place.</p>
                    <ul class="mt-2 list-disc pl-5 text-sm">
                        @foreach ($conflicts as $c)
                            <li data-gpo-conflict="{{ $c['kind'] }}">
                                <code>{{ $c['gpo_path'] }}\{{ $c['name'] }}</code>:
                                @if ($c['kind'] === 'same_value') same value ({{ $c['gpo_value'] }}) in DMS policy
                                @elseif ($c['kind'] === 'different_value') GPO sets {{ $c['gpo_value'] }}, DMS policy sets {{ $c['dms_value'] }}
                                @else DMS policy sets the same value under {{ \Illuminate\Support\Str::before($c['dms_path'], '\\') }} ({{ $c['dms_value'] }}), the GPO under {{ \Illuminate\Support\Str::before($c['gpo_path'], '\\') }} ({{ $c['gpo_value'] }})
                                @endif
                                <a class="underline" href="{{ route('admin.policies.show', $c['policy_id']) }}">{{ $c['policy_name'] }}</a> ({{ $c['assignments'] }} assignment(s))
                                @if ($c['kind'] !== 'same_value') @include('admin.group-policy.partials.conflict-scope', ['c' => $c]) @endif
                            </li>
                        @endforeach
                    </ul>
                </x-ui.alert>
            @endif

            @if ($cache === null)
                <x-ui.card title="Settings not read yet" icon="scroll-text">
                    <p class="text-sm">DMS has not read this GPO's settings from the domain controller yet.</p>
                    @if ($canWrite)
                        <form method="POST" action="{{ route('admin.gpo.settings.read', $guidUrl) }}" class="mt-3">@csrf<x-ui.button type="submit" variant="primary" icon="download">Read settings from the domain</x-ui.button></form>
                    @else
                        <p class="mt-2 text-xs text-slate-500">Reading settings uses samba-tool, which is available where changes are possible.</p>
                    @endif
                </x-ui.card>
            @else
                @if ($stale)
                    <x-ui.alert tone="warning" data-gpo-stale>This GPO changed in the domain since DMS last read it ({{ $cache->read_at->diffForHumans() }}). Read it again before changing settings.
                        @if ($canWrite)<form method="POST" action="{{ route('admin.gpo.settings.read', $guidUrl) }}" class="mt-2">@csrf<x-ui.button type="submit" size="sm" icon="refresh-cw">Read again</x-ui.button></form>@endif
                    </x-ui.alert>
                @else
                    <p class="text-xs text-slate-500">Settings as read {{ $cache->read_at->diffForHumans() }}. @if ($canWrite)<form method="POST" action="{{ route('admin.gpo.settings.read', $guidUrl) }}" class="inline">@csrf<button type="submit" class="underline">Read again</button></form>@endif</p>
                @endif

                <div class="gl-pane" data-gl-pane="settings">
                @include('partials.modern-desk.gpo-tab-settings')
                <form method="POST" action="{{ route('admin.gpo.settings', $guidUrl) }}" class="space-y-5" data-gpo-settings-form>@csrf
                    <input type="hidden" name="base_version" value="{{ $cache->version_number }}">
                    @foreach ($categories as $catKey => $catLabel)
                        @php $items = array_values(array_filter($catalog, fn ($e) => $e['category'] === $catKey)); @endphp
                        @continue($items === [])
                        <x-ui.card :title="$catLabel" icon="sliders-horizontal">
                            @if ($catKey === 'admx')
                                {{-- Imported templates can hold hundreds of settings: one folding section per template category, open when one of its settings is set. --}}
                                <div class="space-y-2" data-gpo-admx>
                                    @foreach (collect($items)->groupBy('group')->sortKeys() as $groupName => $groupItems)
                                        @php $configured = $groupItems->filter(fn ($i) => (string) old('catalog.'.$i['key'], $catalogValues[$i['key']] ?? '') !== '')->count(); @endphp
                                        <details class="rounded-lg border border-slate-200 p-3" @if ($configured > 0) open @endif>
                                            <summary class="cursor-pointer text-sm font-medium"><span translate="no">{{ $groupName }}</span> ({{ $groupItems->count() }} settings, {{ $configured }} set)</summary>
                                            <div class="mt-3 grid gap-4 md:grid-cols-2">
                                                @foreach ($groupItems as $item)
                                                    @include('admin.group-policy.partials.catalog-field', ['item' => $item])
                                                @endforeach
                                            </div>
                                        </details>
                                    @endforeach
                                </div>
                            @else
                            <div class="grid gap-4 md:grid-cols-2">
                                @foreach ($items as $item)
                                    @include('admin.group-policy.partials.catalog-field', ['item' => $item])
                                @endforeach
                            </div>
                            @endif
                        </x-ui.card>
                    @endforeach

                    <x-ui.card title="Other registry settings" description="Settings in this GPO that are not in the list above, and new ones by registry key. Keys are relative to the hive, for example Software\Policies\Microsoft\Windows\System.">
                        <div class="ds-table-wrap">
                            <table class="ds-table" data-gpo-advanced>
                                <thead><tr><th>Applies to</th><th>Key</th><th>Value name</th><th>Type</th><th>Data</th>@if ($editable)<th>Remove</th>@endif</tr></thead>
                                <tbody>
                                @php $row = 0; @endphp
                                @foreach ($other as $entry)
                                    @if ($entry->readOnly())
                                        <tr class="text-slate-500"><td>{{ $entry->class === 'USER' ? 'User' : 'Computer' }}</td><td><code>{{ $entry->keyname }}</code></td><td><code>{{ $entry->valuename }}</code></td><td>{{ $entry->type }}</td><td>{{ is_array($entry->data) ? json_encode($entry->data) : $entry->data }} <x-ui.badge tone="neutral" label="Kept as is" /></td>@if ($editable)<td></td>@endif</tr>
                                    @else
                                        <tr data-advanced-row>
                                            <td><select class="ds-select" name="advanced[{{ $row }}][class]" @disabled(! $editable)><option value="MACHINE" @selected($entry->class === 'MACHINE')>Computer</option><option value="USER" @selected($entry->class === 'USER')>User</option></select></td>
                                            <td><input class="ds-input" name="advanced[{{ $row }}][keyname]" value="{{ $entry->keyname }}" @disabled(! $editable)></td>
                                            <td><input class="ds-input" name="advanced[{{ $row }}][valuename]" value="{{ $entry->valuename }}" @disabled(! $editable)></td>
                                            <td><select class="ds-select" name="advanced[{{ $row }}][type]" @disabled(! $editable)>@foreach (\App\Services\GroupPolicy\GpoRegistryEntry::EDITABLE_TYPES as $t)<option value="{{ $t }}" @selected($entry->type === $t)>{{ $t }}</option>@endforeach</select></td>
                                            <td><input class="ds-input" name="advanced[{{ $row }}][data]" value="{{ $entry->data }}" @disabled(! $editable)>
                                                @if (\App\Services\GroupPolicy\GpoEntryValidator::tattoos($entry))<p class="text-xs text-amber-700">Outside the Policies keys: stays on PCs after the GPO is removed.</p>@endif</td>
                                            @if ($editable)<td><input type="checkbox" name="advanced[{{ $row }}][remove]" value="1" aria-label="Remove this setting"></td>@endif
                                        </tr>
                                        @php $row++; @endphp
                                    @endif
                                @endforeach
                                @if ($editable)
                                    @for ($i = 0; $i < 3; $i++)
                                        <tr data-advanced-new>
                                            <td><select class="ds-select" name="advanced[{{ $row }}][class]"><option value="MACHINE">Computer</option><option value="USER">User</option></select></td>
                                            <td><input class="ds-input" name="advanced[{{ $row }}][keyname]" placeholder="Software\Policies\…"></td>
                                            <td><input class="ds-input" name="advanced[{{ $row }}][valuename]"></td>
                                            <td><select class="ds-select" name="advanced[{{ $row }}][type]">@foreach (\App\Services\GroupPolicy\GpoRegistryEntry::EDITABLE_TYPES as $t)<option value="{{ $t }}">{{ $t }}</option>@endforeach</select></td>
                                            <td><input class="ds-input" name="advanced[{{ $row }}][data]"></td>
                                            <td></td>
                                        </tr>
                                        @php $row++; @endphp
                                    @endfor
                                @endif
                                @if ($other === [] && ! $editable)<tr><td colspan="5" class="text-sm text-slate-500">None.</td></tr>@endif
                                </tbody>
                            </table>
                        </div>
                    </x-ui.card>

                    @if ($editable)
                        <div class="flex items-center gap-3 gl-applybar"><x-ui.button type="submit" variant="primary" icon="circle-check">Save settings</x-ui.button><span class="text-xs text-slate-500">Only the differences are sent to the domain controller.</span></div>
                    @endif
                </form>
                </div>
            @endif
        @endif

        @if ($tab === 'links')
            <div class="gl-pane" data-gl-pane="links">
            @include('partials.modern-desk.gpo-tab-links')
            <div data-gl-classic>
            <x-ui.card title="Where this GPO is linked" description="Order 1 on a container wins when two GPOs there set the same thing. Enforced links also apply below containers that block inheritance." flush>
                @if ($links === [])
                    <x-ui.empty icon="network" title="Not linked" text="This GPO applies nowhere until you link it to the domain or an OU." />
                @else
                    <div class="ds-table-wrap"><table class="ds-table" data-gpo-links>
                        <thead><tr><th>Container</th><th>Order</th><th>Link</th>@if ($canWrite)<th>Change</th>@endif</tr></thead>
                        <tbody>
                        @foreach ($links as $l)
                            @php $sensitive = \App\Services\GroupPolicy\GpoRules::isDomainRoot($l['container']->dn, $baseDn) || \App\Services\GroupPolicy\GpoRules::isDomainControllersOu($l['container']->dn, $baseDn); @endphp
                            <tr data-gpo-link="{{ $l['container']->dn }}">
                                <td><strong>{{ $l['container']->name }}</strong><div class="text-xs text-slate-500"><code>{{ $l['container']->dn }}</code></div></td>
                                <td>{{ $l['link']->order }} of {{ count($l['container']->links) }}</td>
                                <td>@if ($l['link']->disabled())<x-ui.badge tone="neutral" label="Turned off" />@else<x-ui.badge tone="success" label="On" />@endif @if ($l['link']->enforced())<x-ui.badge tone="info" label="Enforced" />@endif</td>
                                @if ($canWrite)
                                    <td class="space-y-2">
                                        <form method="POST" action="{{ route('admin.gpo.links.update') }}" class="flex flex-wrap items-center gap-2">@csrf
                                            <input type="hidden" name="dn" value="{{ $l['container']->dn }}"><input type="hidden" name="guid" value="{{ $guid }}">
                                            <label class="text-xs"><input type="checkbox" name="enforced" value="1" @checked($l['link']->enforced())> Enforced</label>
                                            <label class="text-xs"><input type="checkbox" name="disabled" value="1" @checked($l['link']->disabled())> Turned off</label>
                                            @if ($sensitive)<label class="text-xs"><input type="checkbox" name="confirm_sensitive" value="1" required> I understand this affects {{ \App\Services\GroupPolicy\GpoRules::isDomainRoot($l['container']->dn, $baseDn) ? 'every computer in the domain' : 'every domain controller' }}</label>@endif
                                            <x-ui.button type="submit" size="sm">Save</x-ui.button>
                                        </form>
                                        <div class="flex flex-wrap gap-2">
                                            @foreach (['up' => 'Move up', 'down' => 'Move down'] as $dir => $label)
                                                <form method="POST" action="{{ route('admin.gpo.links.move') }}">@csrf<input type="hidden" name="dn" value="{{ $l['container']->dn }}"><input type="hidden" name="guid" value="{{ $guid }}"><input type="hidden" name="direction" value="{{ $dir }}"><x-ui.button type="submit" size="sm" variant="ghost" :disabled="($dir === 'up' && $l['link']->order === 1) || ($dir === 'down' && $l['link']->order === count($l['container']->links))">{{ $label }}</x-ui.button></form>
                                            @endforeach
                                            <form method="POST" action="{{ route('admin.gpo.links.destroy') }}" onsubmit="return confirm('Remove this link? PCs in that container stop applying the GPO at their next refresh.')">@csrf
                                                <input type="hidden" name="dn" value="{{ $l['container']->dn }}"><input type="hidden" name="guid" value="{{ $guid }}">
                                                @if ($sensitive)<input type="hidden" name="confirm_sensitive" value="1">@endif
                                                <x-ui.button type="submit" size="sm" variant="danger" icon="trash-2">Unlink</x-ui.button>
                                            </form>
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @endif
            </x-ui.card>
            </div>
            @if ($canWrite && $gpo)
                <x-ui.card title="Link to a container" icon="network">
                    <form method="POST" action="{{ route('admin.gpo.links.store') }}" class="grid gap-3 md:grid-cols-2" data-gpo-link-form>@csrf
                        <input type="hidden" name="guid" value="{{ $guid }}">
                        <x-ui.field label="Domain or OU" for="link-dn">
                            <select id="link-dn" name="dn" class="ds-select" required>
                                @foreach ($containers as $c)<option value="{{ $c->dn }}">{{ str_repeat('— ', $c->depth) }}{{ $c->name }}</option>@endforeach
                            </select>
                        </x-ui.field>
                        <div class="space-y-1 text-sm">
                            <label class="block"><input type="checkbox" role="switch" name="enforced" value="1"> Enforced (also applies where inheritance is blocked)</label>
                            <label class="block"><input type="checkbox" role="switch" name="disabled" value="1"> Link but keep turned off</label>
                            <label class="block"><input type="checkbox" role="switch" name="confirm_sensitive" value="1"> I understand that linking to the whole domain or the Domain Controllers OU affects every computer or every domain controller</label>
                        </div>
                        <div class="md:col-span-2"><x-ui.button type="submit" variant="primary">Link</x-ui.button></div>
                    </form>
                </x-ui.card>
            @endif
            </div>
        @endif

        @if ($tab === 'status' && $gpo)
            <div class="gl-pane" data-gl-pane="status">
            @include('partials.modern-desk.gpo-tab-status')
            <div class="space-y-5" data-gl-classic>
            <x-ui.card title="Computer and user parts" description="Turning a part off makes every PC skip it, wherever the GPO is linked. Faster than unlinking, and easy to undo.">
                @if ($editable)
                    <form method="POST" action="{{ route('admin.gpo.status', $guidUrl) }}" class="flex flex-wrap items-end gap-4" data-gpo-status-form>@csrf
                        <x-ui.field label="Computer part"><select class="ds-select" name="computer"><option value="1" @selected($gpo->computerEnabled())>On</option><option value="0" @selected(! $gpo->computerEnabled())>Off</option></select></x-ui.field>
                        <x-ui.field label="User part"><select class="ds-select" name="user"><option value="1" @selected($gpo->userEnabled())>On</option><option value="0" @selected(! $gpo->userEnabled())>Off</option></select></x-ui.field>
                        <x-ui.button type="submit" variant="primary">Save</x-ui.button>
                    </form>
                @else
                    <p class="text-sm">Computer part: <strong>{{ $gpo->computerEnabled() ? 'On' : 'Off' }}</strong>. User part: <strong>{{ $gpo->userEnabled() ? 'On' : 'Off' }}</strong>.</p>
                @endif
            </x-ui.card>
            <x-ui.card title="Details">
                <dl class="grid gap-2 text-sm md:grid-cols-2">
                    <div><dt class="text-xs uppercase text-slate-500">Identifier</dt><dd><code>{{ $gpo->guid }}</code></dd></div>
                    <div><dt class="text-xs uppercase text-slate-500">Created</dt><dd>{{ $gpo->created?->setTimezone(config('app.timezone'))->format('Y-m-d H:i') ?? '-' }}</dd></div>
                    <div><dt class="text-xs uppercase text-slate-500">Changed</dt><dd>{{ $gpo->changed?->setTimezone(config('app.timezone'))->format('Y-m-d H:i') ?? '-' }}</dd></div>
                    <div><dt class="text-xs uppercase text-slate-500">Directory entry</dt><dd><code class="break-all">{{ $gpo->dn }}</code></dd></div>
                </dl>
            </x-ui.card>
            </div>
            <div class="gl-pn__actions space-y-5">
            @if ($canWrite)
                <x-ui.card title="Export" icon="download" description="Download this GPO as a DMS file: its registry settings, which parts are on, its WMI filter and its security filtering (group names). Import it here or in another DMS. Links are not exported." data-gpo-export>
                    <x-ui.button :href="route('admin.gpo.export', $guidUrl)" icon="download">Download export file</x-ui.button>
                </x-ui.card>
                <x-ui.card title="Copy" icon="copy" description="A new GPO with the registry settings of this one, not linked anywhere yet. Security settings, scripts and other parts DMS does not write are not copied." data-gpo-copy>
                    <form method="POST" action="{{ route('admin.gpo.copy', $guidUrl) }}" class="flex flex-wrap items-end gap-3">@csrf
                        <x-ui.field label="Name of the copy" for="gpo-copy"><input id="gpo-copy" class="ds-input" name="name" required maxlength="200"></x-ui.field>
                        <x-ui.button type="submit" icon="copy">Copy</x-ui.button>
                    </form>
                </x-ui.card>
            @endif
            @if ($editable)
                <x-ui.card title="Rename" icon="pencil">
                    <form method="POST" action="{{ route('admin.gpo.rename', $guidUrl) }}" class="flex flex-wrap items-end gap-3">@csrf
                        <x-ui.field label="New name" for="gpo-rename"><input id="gpo-rename" class="ds-input" name="name" required maxlength="200" value="{{ $gpo->name }}"></x-ui.field>
                        <x-ui.button type="submit">Rename</x-ui.button>
                    </form>
                </x-ui.card>
                <x-ui.card class="border-rose-300 dark:border-rose-400/30" title="Delete this GPO" icon="trash-2" description="Removes the GPO and all its links. DMS first keeps a backup copy on the DMS server.">
                    <form method="POST" action="{{ route('admin.gpo.destroy', $guidUrl) }}" class="flex flex-wrap items-end gap-3" data-gpo-delete>@csrf
                        <x-ui.field label="Type the name to confirm" for="gpo-confirm"><input id="gpo-confirm" class="ds-input" name="confirm_name" required placeholder="{{ $gpo->name }}"></x-ui.field>
                        <x-ui.button type="submit" variant="danger" icon="trash-2">Delete</x-ui.button>
                    </form>
                </x-ui.card>
            @endif
            </div>
            </div>
        @endif

        @if ($tab === 'filtering' && $gpo)
            <div class="gl-pane" data-gl-pane="filtering">
            @include('admin.group-policy.partials.filtering')
            </div>
        @endif

        @if ($tab === 'history')
            @php $historyActors = \App\Models\User::query()->whereIn('id', $history->pluck('actor_user_id')->filter()->unique()->all())->pluck('name', 'id'); @endphp
            @include('partials.modern-desk.gpo-tab-history', ['actors' => $historyActors])
            <div data-gl-classic>
            @include('admin.group-policy.partials.history-table', ['changes' => $history, 'actors' => $historyActors])
            </div>
        @endif

        @if ($tab === 'pcs')
            @include('partials.modern-desk.gpo-tab-pcs')
            <div data-gl-classic>
            <x-ui.card title="PCs that reported this GPO" description="From the latest Group Policy report of each PC (agent 1.7.9 or newer). Ask a PC for a new report from its page." flush>
                @if ($reports->isEmpty())
                    <x-ui.empty icon="monitor" title="No PC has reported this GPO yet" text="Reports arrive daily, or open a PC and choose Collect report." />
                @else
                    <div class="ds-table-wrap"><table class="ds-table" data-gpo-pcs>
                        <thead><tr><th>PC</th><th>Part</th><th>Result</th><th>Linked at</th></tr></thead>
                        <tbody>
                        @foreach ($reports as $r)
                            <tr data-gpo-pc-state="{{ $r->state }}">
                                <td><a class="underline" href="{{ route('admin.gpo.device', $r->device_id) }}">{{ $deviceNames[$r->device_id] ?? $r->device_id }}</a></td>
                                <td>{{ $r->scope === 'user' ? 'User' : 'Computer' }}</td>
                                <td>@if ($r->state === 'applied')<x-ui.badge tone="success" label="Applied" />@else<x-ui.badge tone="warning" label="Not applied" /> <span class="text-xs">{{ $reasonLabels[$r->reason] ?? $r->reason }}</span>@endif</td>
                                <td class="text-xs"><code>{{ $r->link_som }}</code></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @endif
            </x-ui.card>
            </div>
        @endif
    </div>
</x-admin-layout>
