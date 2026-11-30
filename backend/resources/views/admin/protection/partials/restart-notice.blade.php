@php
    use App\Support\Protection\ProtectionFormat;

    // $summary: a command's result_summary. Amber notice when a requested restart was not scheduled, plus the engine's warnings.
    $restartNotice = ProtectionFormat::restartNotice(is_array($summary ?? null) ? $summary : null);
    $engineWarnings = (array) data_get($summary, 'warnings', []);
@endphp
@if ($restartNotice)
    <p class="mt-1 rounded border border-amber-300 bg-amber-50 px-2 py-1 text-[11px] font-medium text-amber-950" data-restart-not-scheduled role="status">{{ $restartNotice }}</p>
@endif
@foreach ($engineWarnings as $warning)
    @if (is_string($warning) && ! ($restartNotice && str_contains($warning, 'restart_loop_guard')))<p class="mt-1 rounded border border-amber-200 bg-amber-50 px-2 py-1 text-[11px] text-amber-900" data-engine-warning>{{ $warning }}</p>@endif
@endforeach
