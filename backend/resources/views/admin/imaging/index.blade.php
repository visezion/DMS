<x-admin-layout title="Windows images" heading="Imaging">
    @php
        $statusTone = ['draft' => 'neutral', 'approved' => 'success', 'retired' => 'neutral'];
    @endphp
    <div class="space-y-5" data-imaging-index>
        @include('admin.imaging.partials.subnav', ['title' => 'Windows images', 'description' => 'Standard Windows images for lab PCs', 'icon' => 'hard-drive'])

        <x-ui.alert tone="info">
            <div>
                An image is a Windows installation captured once and put on many computers. Each image has numbered versions; only an
                <strong>approved</strong> version that is <strong>generalized</strong> (sysprep) and has no enrolled DMS agent inside can be deployed (a <a class="underline" href="{{ route('admin.imaging.sealed') }}">sealed agent</a> is fine).
                Computers need an active <a class="underline" href="{{ route('admin.imaging.boot') }}">boot environment</a> to re-image themselves.
            </div>
        </x-ui.alert>

        <x-ui.card title="Images" icon="hard-drive" flush>
            @if ($images->isEmpty())
                <x-ui.empty icon="hard-drive" title="No images yet" text="Create an image below, then add its first version from a WIM file (for example install.wim from Windows installation media)." />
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

        @if ($canManage)
            <x-ui.card title="Create an image" icon="plus" description="A name for a standard installation, for example the image of one lab. Versions are added on its page.">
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
