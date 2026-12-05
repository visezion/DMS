{{-- A table of Imaging files with their state. Params: $files, $canManage. --}}
<div class="ds-table-wrap"><table class="ds-table" data-imaging-files>
    <thead><tr><th>File</th><th>State</th><th>Size</th><th>SHA-256</th><th>Added</th>@if ($canManage)<th></th>@endif</tr></thead>
    <tbody>
    @foreach ($files as $file)
        <tr data-imaging-file="{{ $file->id }}" data-status="{{ $file->status }}">
            <td><span class="font-medium">{{ $file->file_name }}</span><div class="text-xs text-slate-500">{{ $file->origin === 'registered' ? 'registered from the server' : ($file->origin === 'capture' ? 'captured by DMS' : 'uploaded') }}</div></td>
            <td>
                @switch ($file->status)
                    @case ('uploading') <x-ui.badge tone="warning">uploading {{ $file->progress() }}%</x-ui.badge> @break
                    @case ('hashing') <x-ui.badge tone="info">being checked</x-ui.badge> @break
                    @case ('ready') <x-ui.badge tone="success">checked</x-ui.badge> @break
                    @default <x-ui.badge tone="danger">failed</x-ui.badge><div class="text-xs text-rose-700">{{ $file->error }}</div>
                @endswitch
            </td>
            <td class="whitespace-nowrap">{{ \App\Services\Imaging\ChunkedUploadService::humanBytes((int) $file->expected_bytes) }}</td>
            <td><code class="text-xs" title="{{ $file->sha256 }}">{{ $file->sha256 ? substr($file->sha256, 0, 16).'…' : '' }}</code></td>
            <td class="whitespace-nowrap text-xs">{{ $file->created_at?->format('Y-m-d H:i') }}</td>
            @if ($canManage)
                <td class="whitespace-nowrap">
                    @if (in_array($file->status, ['uploading', 'failed'], true))
                        <form method="POST" action="{{ route('admin.imaging.uploads.destroy', $file->id) }}" class="inline" onsubmit="return confirm('Delete this file?')">@csrf<x-ui.button type="submit" size="sm" variant="danger" icon="trash-2">Delete</x-ui.button></form>
                    @endif
                </td>
            @endif
        </tr>
    @endforeach
    </tbody>
</table></div>
