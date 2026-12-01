@php
    use App\Support\Protection\PlainStatus;
    use App\Support\Protection\ProtectionFormat;

    // $summary: a command's result_summary. Amber notice when a requested restart was not scheduled, plus the engine's warnings.
    // Optional: $offerRestart + $deviceId + $ops show a secondary "Restart now (override)" button; it only starts the normal
    // Restart action (review page, reason, permission and audit are unchanged) with the force box ticked.
    $restartNotice = ProtectionFormat::restartNotice(is_array($summary ?? null) ? $summary : null);
    $deferral = ProtectionFormat::restartDeferral(is_array($summary ?? null) ? $summary : null);
    $engineWarnings = (array) data_get($summary, 'warnings', []);
    $showOverride = ($offerRestart ?? false) && ! empty($deviceId) && PlainStatus::available($ops ?? [], 'restart');
@endphp
@if ($restartNotice)
    <div class="mt-1 rounded border border-amber-300 bg-amber-50 px-2 py-1 text-[11px] font-medium text-amber-950" data-restart-not-scheduled data-restart-deferred="{{ $deferral['reason'] }}" role="status">
        <p>{{ $restartNotice }}</p>
        @if ($showOverride)
            <form method="POST" action="{{ route('admin.protection.actions.start') }}" class="mt-1" data-restart-override>
                @csrf
                <input type="hidden" name="return_to" value="{{ url()->full() }}">
                <input type="hidden" name="device_ids[]" value="{{ $deviceId }}">
                <input type="hidden" name="op" value="restart">
                <input type="hidden" name="force" value="1">
                <button type="submit" class="pr-btn pr-btn-secondary pr-btn-sm">Restart now (override)</button>
            </form>
        @endif
    </div>
@endif
@foreach ($engineWarnings as $warning)
    @if (is_string($warning) && ! ($restartNotice && str_contains($warning, 'restart_loop_guard')))<p class="mt-1 rounded border border-amber-200 bg-amber-50 px-2 py-1 text-[11px] text-amber-900" data-engine-warning>{{ $warning }}</p>@endif
@endforeach
