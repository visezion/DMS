@php
    $protectionError = $protectionError ?? session('protection_error');
    $protectionBatch = session('protection_batch');
@endphp

@if (is_array($protectionError) && ! empty($protectionError['message']))
    <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-protection-error>
        @php
            // Validation errors read as a form message, not the API wording ("The given data was invalid. validation_failed
            // params.tasks: ...", GUI test): readable field names, no code badge.
            $isValidation = ($protectionError['code'] ?? null) === 'validation_failed';
        @endphp
        <div class="flex flex-wrap items-center gap-2">
            <p class="font-semibold">{{ $isValidation ? 'Check these fields:' : $protectionError['message'] }}</p>
            @if (! empty($protectionError['code']) && ! $isValidation)
                <x-protection.badge tone="rose" class="pr-mono">{{ $protectionError['code'] }}</x-protection.badge>
            @endif
        </div>
        @php
            $hint = \App\Support\Protection\ProtectionFormat::errorHint($protectionError['code'] ?? null);
            $fieldLabel = function (string $field): string { $bare = preg_replace('/^(params|config|payload)\./', '', $field); $key = 'validation.attributes.'.$bare; $named = trans($key); return $named !== $key ? ucfirst((string) $named) : ucfirst(str_replace(['.', '_'], ' ', $bare)); };
            $fieldErrors = collect($protectionError['errors'] ?? [])->flatMap(fn ($messages, $field) => collect((array) $messages)->map(fn ($m) => [
                'field' => $fieldLabel((string) $field),
                'message' => str_ends_with((string) $field, 'target_id') && str_contains((string) $m, 'UUID') ? 'Choose the group or device.' : $m,
            ]));
        @endphp
        @if ($hint)
            <p class="mt-1 text-xs text-rose-800">{{ $hint }}</p>
        @endif
        @if ($fieldErrors->isNotEmpty())
            <ul class="mt-2 list-disc space-y-0.5 pl-5 text-xs">
                @foreach ($fieldErrors->take(15) as $row)
                    <li><span class="font-medium">{{ $row['field'] }}</span>: {{ $row['message'] }}</li>
                @endforeach
            </ul>
        @endif
    </section>
@endif

@if (is_array($protectionBatch))
    @php
        $summary = $protectionBatch['summary'] ?? [];
        $status = $protectionBatch['status'] ?? 'unchanged';
        $allSkipped = $status !== 'queued' && $status !== 'pending_approval' && ($summary['created'] ?? 0) === 0
            && ($summary['duplicates'] ?? 0) === 0 && ($summary['skipped'] ?? 0) > 0;
        $box = match ($status) {
            'queued' => 'border-emerald-200 bg-emerald-50 text-emerald-950',
            'pending_approval' => 'border-amber-300 bg-amber-50 text-amber-950',
            default => $allSkipped ? 'border-amber-300 bg-amber-50 text-amber-950' : 'border-slate-200 bg-slate-50 text-slate-900',
        };
        $headline = match ($status) {
            'queued' => 'Queued for delivery',
            'pending_approval' => 'Waiting for approval: no job exists yet',
            default => $allSkipped ? 'Nothing was sent: the selected devices were skipped' : 'Nothing new was created',
        };
        $firstBatch = ($protectionBatch['batch_ids'] ?? [])[0] ?? null;
    @endphp
    <section class="rounded-2xl border p-4 text-sm {{ $box }}" data-protection-batch data-batch-status="{{ $status }}">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <p class="text-[11px] font-semibold uppercase tracking-[0.18em] opacity-70">Result</p>
                <h3 class="mt-1 text-base font-semibold"><span>{{ $protectionBatch['label'] ?? 'Action' }}</span>: <span>{{ $headline }}</span></h3>
            </div>
            @if ($firstBatch)
                <a href="{{ route('admin.protection.batches.show', ['batchId' => $firstBatch]) }}" class="pr-btn pr-btn-secondary pr-btn-sm">Follow this batch</a>
            @endif
        </div>

        <dl class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div><dt class="text-[11px] uppercase tracking-wide opacity-70">Requested</dt><dd class="text-xl font-semibold" data-batch-requested>{{ $summary['requested'] ?? 0 }}</dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide opacity-70">Created</dt><dd class="text-xl font-semibold" data-batch-created>{{ $summary['created'] ?? 0 }}</dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide opacity-70">Duplicates</dt><dd class="text-xl font-semibold" data-batch-duplicates>{{ $summary['duplicates'] ?? 0 }}</dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide opacity-70">Skipped</dt><dd class="text-xl font-semibold" data-batch-skipped>{{ $summary['skipped'] ?? 0 }}</dd></div>
        </dl>

        @if ($status === 'pending_approval')
            <p class="mt-3 text-xs">An admin with the permission that decides this request must confirm it with their password first, and nothing is sent to the devices before that. Approvals wait 24 hours.
                <a href="{{ route('admin.protection.recovery') }}" class="font-semibold underline">Open the approvals inbox</a>.</p>
        @elseif ($status === 'queued')
            <p class="mt-3 text-xs">Devices receive the command when they next check in (the agent polls about once a minute). Offline devices receive it when they return, until it expires.</p>
        @endif
        @if (($summary['duplicates'] ?? 0) > 0)
            <p class="mt-2 text-xs">Duplicates are identical commands that were already waiting for the same device; no second job was created for them.</p>
        @endif

        @if (! empty($protectionBatch['skipped']))
            <div class="mt-3">
                <p class="text-xs font-semibold">Skipped devices</p>
                <ul class="mt-1 space-y-1 text-xs">
                    @foreach ($protectionBatch['skipped'] as $row)
                        <li title="{{ $row['code'] }}"><span class="font-medium" @if (isset($row['hostname'])) translate="no" @endif>{{ $row['hostname'] ?? 'Unknown device' }}</span>: {{ $row['reason'] }}</li>
                    @endforeach
                    @if (($protectionBatch['skipped_more'] ?? 0) > 0)
                        <li class="opacity-70">and {{ $protectionBatch['skipped_more'] }} more</li>
                    @endif
                </ul>
            </div>
        @endif

        @if (! empty($protectionBatch['failed']))
            <div class="mt-3">
                <p class="text-xs font-semibold">Created but could not be dispatched</p>
                <ul class="mt-1 space-y-1 text-xs">
                    @foreach ($protectionBatch['failed'] as $row)
                        <li><span class="font-medium">{{ $row['hostname'] ?? 'Unknown device' }}</span> <x-protection.badge tone="rose" class="pr-mono">{{ $row['code'] }}</x-protection.badge> {{ $row['message'] }}</li>
                    @endforeach
                    @if (($protectionBatch['failed_more'] ?? 0) > 0)
                        <li class="opacity-70">and {{ $protectionBatch['failed_more'] }} more</li>
                    @endif
                </ul>
            </div>
        @endif
    </section>
@endif
