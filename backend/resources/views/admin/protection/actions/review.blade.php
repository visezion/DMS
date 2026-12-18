@php
    $tone = $op->tone;
    $confirmClass = match ($tone) { 'danger' => 'pr-btn-danger', 'caution' => 'pr-btn-caution', default => 'pr-btn-primary' };
    $warnBox = $tone === 'danger' ? 'border-rose-300 bg-rose-50 text-rose-950' : 'border-amber-300 bg-amber-50 text-amber-950';
    $noun = trans_choice('protection-review.devices', $count);
    $returnTo = $payload['return_to'] ?? route('admin.protection.devices');
    $skipped = $skipped ?? [];
    $sendCount = max(0, $count - count($skipped));
    $allSkipped = $count > 0 && $sendCount === 0;
@endphp
<x-protection.page :title="'Review: '.$op->label" description="Check before confirming" help="Nothing has been sent yet. Check which devices are affected and what will happen, then confirm.">
    {{-- Modern view only: the confirmation sheet header (partials/modern-desk/protection-pc-review); it replaces the affected-devices card below. --}}
    @include('partials.modern-desk.protection-pc-review')

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-review-targets data-pd-classic>
        <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Affected devices</p>
        <p class="mt-2 text-4xl font-semibold text-slate-900" data-target-count>{{ number_format($count) }} <span class="text-lg font-normal text-slate-500">{{ $noun }}</span></p>
        <p class="mt-1 text-sm text-slate-600">{{ $payload['description'] }}</p>
        <p class="mt-3 flex flex-wrap gap-1.5">
            @foreach ($payload['sample'] as $device)
                <x-protection.badge wrap translate="no">{{ $device['hostname'] ?? $device['id'] }}</x-protection.badge>
            @endforeach
            @if ($count > count($payload['sample']))
                <span class="text-xs text-slate-500">and {{ number_format($count - count($payload['sample'])) }} more</span>
            @endif
        </p>
    </section>

    @if ($skipped !== [])
        <section class="rounded-2xl border border-amber-300 bg-amber-50 p-5 text-sm text-amber-950 shadow-sm" data-review-skipped>
            @if ($allSkipped)
                <p class="text-base font-semibold">Nothing to do: {{ $count === 1 ? 'the selected PC would be skipped' : 'every selected PC would be skipped' }}</p>
                <p class="mt-1">This action cannot run on {{ $count === 1 ? 'it' : 'them' }}, so nothing would be sent. Choose another action or other PCs.</p>
            @else
                <p class="text-base font-semibold">{{ number_format(count($skipped)) }} of {{ number_format($count) }} selected PCs will be skipped</p>
                <p class="mt-1">The action is sent to the other {{ number_format($sendCount) }}.</p>
            @endif
            <ul class="mt-3 space-y-1 text-xs">
                @foreach (array_slice($skipped, 0, 20) as $row)
                    <li><span class="font-medium" @if (isset($row['hostname'])) translate="no" @endif>{{ $row['hostname'] ?? 'Unknown device' }}</span>: {{ $row['reason'] }}</li>
                @endforeach
                @if (count($skipped) > 20)
                    <li class="opacity-70">and {{ number_format(count($skipped) - 20) }} more</li>
                @endif
            </ul>
        </section>
    @endif

    <section class="rounded-2xl border p-5 text-sm shadow-sm {{ $op->warning ? $warnBox : 'border-slate-200 bg-white text-slate-800' }}" data-review-impact>
        <p class="text-base font-semibold">{{ $op->label }}</p>
        <p class="mt-1">{{ $op->summary }}</p>
        @if ($op->warning)<p class="mt-2 font-medium">{{ $op->warning }}</p>@endif
        @if ($op->alwaysNeedsApproval())
            <p class="mt-2 rounded-lg border border-rose-300 bg-white p-2 text-xs text-rose-900">This is a dangerous action: confirm it with your own password below. It is sent as soon as you confirm, and the confirmation is recorded in the audit log.</p>
        @endif
        @if (\App\Services\Protection\ProtectionActionCatalog::definition($op->action)['requires_engine'])
            <p class="mt-2 text-xs opacity-80">Devices that report the engine as not installed are skipped and listed in the result.</p>
        @endif
        @if ($op->key === 'engine_install')
            <p class="mt-2 text-xs opacity-80">Devices that already run the chosen version are skipped unless you force the install.</p>
        @endif
        @if ($op->key === 'wake_on_lan')
            <p class="mt-2 text-xs opacity-80">Devices that checked in recently are skipped: they are already awake.</p>
        @endif
        <p class="mt-2 text-xs opacity-80">A newer mode or configuration command for the same device replaces an older one that has not been delivered yet.</p>
    </section>

    @if ($allSkipped)
        <div class="flex flex-wrap items-center gap-3">
            <a href="{{ $returnTo }}" class="pr-btn pr-btn-secondary" data-review-back>Back to the computers</a>
        </div>
    @else
    <form method="POST" action="{{ route('admin.protection.actions.confirm', ['token' => $token]) }}" class="space-y-5 pd-plain" id="review-form">
        @csrf

        @if ($op->fields)
            @include('admin.protection.actions.fields.'.$op->fields)
        @endif

        @if ($op->canRestart())
            @include('admin.protection.actions.fields.restart-timing')
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <label for="rv-reason" class="pr-label">Reason @if ($op->reasonRequired())<span class="text-rose-600">(required, at least 3 characters)</span>@else<span class="font-normal text-slate-500">(optional, kept with the command and in the audit log)</span>@endif</label>
            <textarea id="rv-reason" name="reason" rows="2" maxlength="500" class="pr-field" @if ($op->reasonRequired()) required minlength="3" @endif>{{ $v['reason'] }}</textarea>
            @error('reason')<p class="pr-error">{{ $message }}</p>@enderror

            <details class="mt-4">
                <summary class="pr-summary text-xs font-semibold text-slate-600">Delivery options</summary>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div>
                        <label for="rv-expiry" class="pr-label">Expires after (minutes, 1-10080)</label>
                        <input id="rv-expiry" type="number" name="expires_in_minutes" min="1" max="10080" value="{{ $v['expires_in_minutes'] }}" placeholder="{{ $expiryDefault }} (default)" class="pr-field">
                        <p class="pr-hint">If a device has not picked the command up by then, it expires and is never run.</p>
                        @error('expires_in_minutes')<p class="pr-error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="rv-stagger" class="pr-label">Spread delivery (seconds between devices, 0-3600)</label>
                        <input id="rv-stagger" type="number" name="stagger_seconds" min="0" max="3600" value="{{ $v['stagger_seconds'] }}" placeholder="0 (all at once)" class="pr-field">
                        <p class="pr-hint">Each device becomes deliverable this many seconds after the one before it. Useful so a whole lab does not restart at once.</p>
                        @error('stagger_seconds')<p class="pr-error">{{ $message }}</p>@enderror
                    </div>
                </div>
            </details>
        </section>

        @if ($op->alwaysNeedsApproval())
            <section class="rounded-2xl border border-rose-300 bg-white p-5 shadow-sm">
                <x-ui.confirm-password />
            </section>
        @endif

        <div class="flex flex-wrap items-center gap-3">
            <button type="submit" class="pr-btn {{ $confirmClass }}" data-confirm-action>{{ trans_choice('protection-review.confirm', $sendCount, ['label' => app(\App\Support\UiTextLocalizer::class)->translatePlain($op->label, app()->getLocale())['text'], 'count' => number_format($sendCount)]) }}</button>
            <a href="{{ $returnTo }}" class="pr-btn pr-btn-secondary">Cancel, send nothing</a>
        </div>
    </form>
    @endif
</x-protection.page>
