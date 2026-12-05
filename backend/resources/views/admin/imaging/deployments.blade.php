<x-admin-layout title="Image deployments" heading="Imaging">
    <div class="space-y-5" data-imaging-deployments>
        @include('admin.imaging.partials.subnav', ['title' => 'Image deployments', 'description' => 'Re-images and captures, newest first', 'icon' => 'hard-drive'])

        <div class="flex flex-wrap gap-2 text-sm">
            @foreach (['' => 'All', 'active' => 'In progress', 'done' => 'Done', 'failed' => 'Failed', 'stalled' => 'Stalled', 'cancelled' => 'Cancelled'] as $key => $label)
                <a href="{{ route('admin.imaging.deployments', $key !== '' ? ['status' => $key] : []) }}" class="rounded-full border px-3 py-1 {{ $status === $key ? 'bg-slate-900 text-white' : 'bg-white' }}">{{ $label }}@if ($key !== '' && $key !== 'active') ({{ (int) ($counts[$key] ?? 0) }})@endif</a>
            @endforeach
        </div>

        <x-ui.card title="Deployments" icon="list-checks" flush>
            @if ($deployments->isEmpty())
                <x-ui.empty icon="hard-drive" title="Nothing yet" text="Open an approved version on the Images page and choose Deploy, or capture a reference PC from an image's page." />
            @else
                <div class="ds-table-wrap"><table class="ds-table" data-imaging-deployment-list>
                    <thead><tr><th>Computer</th><th>What</th><th>State</th><th>Requested</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($deployments as $d)
                        <tr data-imaging-deployment="{{ $d->id }}" data-status="{{ $d->status }}">
                            <td><strong>{{ $d->device?->hostname ?? 'deleted PC' }}</strong>@if ($d->pilot)<div class="text-xs text-slate-500">pilot</div>@endif</td>
                            <td>{{ $d->kind === 'capture' ? 'Capture' : ($d->version?->image?->name.' v'.$d->version?->version) }}</td>
                            <td>@include('admin.imaging.partials.status-badge', ['status' => $d->status])@if ($d->error)<div class="text-xs text-rose-700">{{ \Illuminate\Support\Str::limit($d->error, 140) }}</div>@endif</td>
                            <td class="whitespace-nowrap text-xs">{{ $d->created_at?->format('Y-m-d H:i') }}@if ($d->scheduled_at)<div>starts {{ $d->scheduled_at->format('Y-m-d H:i') }}</div>@endif</td>
                            <td><x-ui.button size="sm" variant="ghost" :href="route('admin.imaging.deployments.show', $d)">Details</x-ui.button></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                <div class="p-3">{{ $deployments->links() }}</div>
            @endif
        </x-ui.card>
    </div>
</x-admin-layout>
