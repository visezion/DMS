<x-admin-layout title="Windows images" heading="Imaging">
    @php
        $statusTone = ['draft' => 'neutral', 'approved' => 'success', 'retired' => 'neutral'];
    @endphp
    <div class="space-y-5" data-img-page data-imaging-index>
        @include('admin.imaging.partials.subnav', ['title' => 'Windows images', 'description' => 'Standard Windows images for lab PCs', 'icon' => 'hard-drive'])

        @php
            $allDone = $setupSummary['done'] === $setupSummary['total'];
            $approvedCount = $versionsByImage->sum(fn ($v) => collect($v)->where('status', 'approved')->count());
        @endphp
        @include('admin.imaging.partials.modern-index')

        <div class="space-y-5" data-img-classic>
        <x-ui.hero :tone="$allDone ? 'success' : 'warning'" icon="hard-drive" title="Setup checklist" data-imaging-setup>
            <x-slot:aside>
                <div class="flex justify-center md:justify-end"><x-ui.progress :ring="true" :value="$setupSummary['done']" :max="max(1, $setupSummary['total'])" label="Setup steps done" :size="96" :tone="$allDone ? 'success' : null" /></div>
            </x-slot:aside>
            <details @if (! $allDone) open @endif>
                <summary class="cursor-pointer text-sm">
                    <strong>{{ $setupSummary['done'] }} of {{ $setupSummary['total'] }} steps done.</strong>
                    @if ($setupSummary['next'])
                        Next: {{ $setupSummary['next']['title'] }}.
                    @else
                        Imaging is set up; the optional checks below improve it.
                    @endif
                </summary>
                <ol class="mt-3 space-y-2" data-imaging-setup-steps>
                    @foreach ($setup as $step)
                        <li class="flex items-start gap-3 rounded-lg border p-3 {{ $step['done'] ? 'border-emerald-200 bg-emerald-50/50' : (($setupSummary['next']['key'] ?? null) === $step['key'] ? 'border-amber-300 bg-amber-50' : 'border-slate-200') }}" data-imaging-setup-step="{{ $step['key'] }}" data-done="{{ $step['done'] ? '1' : '0' }}">
                            <x-icon :name="$step['done'] ? 'circle-check' : ($step['optional'] ? 'circle-dashed' : 'circle-x')" :size="20" class="{{ $step['done'] ? 'text-emerald-600' : 'text-slate-400' }} mt-0.5 shrink-0" />
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-medium">{{ $step['title'] }}@if ($step['optional']) <span class="text-xs font-normal text-slate-500">(optional)</span>@endif</p>
                                <p class="text-xs text-slate-600">{{ $step['detail'] }}</p>
                            </div>
                            @if (! $step['done'] && $step['url'])
                                <x-ui.button :href="$step['url']" size="sm" class="shrink-0">{{ $step['action'] }}</x-ui.button>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </details>
        </x-ui.hero>

        <section class="ds-stats" aria-label="Image summary">
            <x-ui.stat label="Images" :value="$images->count()" icon="hard-drive" />
            <x-ui.stat label="Approved versions" :value="$approvedCount" icon="circle-check" :tone="$approvedCount === 0 && $images->isNotEmpty() ? 'warning' : null" />
            <x-ui.stat label="Image files not used yet" :value="$pendingFiles->count()" icon="upload" />
        </section>

        </div>

        <x-ui.alert tone="info">
            <div>
                An image is a Windows installation captured once and put on many computers. Each image has numbered versions; only an
                <strong>approved</strong> version that is <strong>generalized</strong> (sysprep) and has no enrolled DMS agent inside can be deployed (a <a class="underline" href="{{ route('admin.imaging.sealed') }}">sealed agent</a> is fine).
                Computers need an active <a class="underline" href="{{ route('admin.imaging.boot') }}">boot environment</a> to re-image themselves.
            </div>
        </x-ui.alert>

        <div data-img-classic>
        <x-ui.card title="Images" icon="hard-drive" flush>
            @if ($images->isEmpty())
                <x-ui.empty icon="hard-drive" title="No images yet" text="Create an image below, then add its first version from a WIM file (for example install.wim from Windows installation media).">@if ($canManage)<x-ui.button variant="primary" icon="plus" href="#create-image">Create an image</x-ui.button>@endif</x-ui.empty>
            @else
                <div class="ds-table-wrap"><table class="ds-table" data-imaging-images>
                    <thead><tr><th>Image</th><th>Architecture</th><th>Latest version</th><th>Approved</th><th>Versions</th></tr></thead>
                    <tbody>
                    @foreach ($images as $image)
                        @php
                            $versions = $versionsByImage->get($image->id, collect());
                            $latest = $versions->first();
                            $approved = $versions->firstWhere('status', 'approved');
                        @endphp
                        <tr data-imaging-image="{{ $image->id }}">
                            <td><a class="font-medium underline" href="{{ route('admin.imaging.show', $image) }}">{{ $image->name }}</a>@if ($image->description)<div class="text-xs text-slate-500">{{ $image->description }}</div>@endif</td>
                            <td>{{ $image->architecture }}</td>
                            <td>@if ($latest)v{{ $latest->version }} <x-ui.badge :tone="$statusTone[$latest->status] ?? 'neutral'">{{ $latest->status }}</x-ui.badge>@if ($latest->os_build)<div class="text-xs text-slate-500">{{ $latest->edition_id }} {{ $latest->os_build }}</div>@endif @else <span class="text-slate-500">none</span>@endif</td>
                            <td>{{ $approved ? 'v'.$approved->version : 'none' }}</td>
                            <td>{{ $image->versions_count }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-ui.card>
        </div>

        @if ($canManage)
            <x-ui.card id="create-image" title="Create an image" icon="plus" description="A name for a standard installation, for example the image of one lab. Versions are added on its page.">
                <form method="POST" action="{{ route('admin.imaging.store') }}" class="grid gap-3 md:grid-cols-3" data-imaging-create>@csrf
                    <x-ui.field label="Name" for="img-name"><input id="img-name" class="ds-input" name="name" required maxlength="120" value="{{ old('name') }}" placeholder="Lab 2 - Windows 11 Education"></x-ui.field>
                    <x-ui.field label="Architecture" for="img-arch"><select id="img-arch" class="ds-select" name="architecture"><option value="amd64">64-bit Intel/AMD (amd64)</option><option value="arm64">ARM64</option></select></x-ui.field>
                    <x-ui.field label="Description (optional)" for="img-desc"><input id="img-desc" class="ds-input" name="description" maxlength="1000" value="{{ old('description') }}"></x-ui.field>
                    <div class="md:col-span-3"><x-ui.button type="submit" variant="primary" icon="plus">Create image</x-ui.button></div>
                </form>
            </x-ui.card>
        @endif

        @if ($pendingFiles->isNotEmpty())
            <x-ui.card title="Image files not used yet" icon="upload" description="Uploads in progress, files being checked and checked files waiting to become a version. Unfinished uploads are deleted after 48 hours without progress." flush>
                @include('admin.imaging.partials.files', ['files' => $pendingFiles, 'canManage' => $canManage])
            </x-ui.card>
        @endif
    </div>
</x-admin-layout>
