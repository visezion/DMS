{{--
    Modern view, Imaging > Deployments: "The departures board". Three big tallies, a segmented filter and one row per re-image or capture with a
    five-leg track (requested, downloaded, armed, back and enrolled, finished) lit by the real timestamps. Same $deployments, $counts and $status as the classic page.
--}}
@php
    $mdFilters = ['' => 'All', 'active' => 'In progress', 'done' => 'Done', 'failed' => 'Failed', 'stalled' => 'Stalled', 'cancelled' => 'Canceled'];
@endphp
<div class="mu-only space-y-5" data-img-modern="deployments">
    <section class="mi-tally" aria-label="Deployment summary">
        <div class="mu-lg"><b>{{ (int) ($counts['done'] ?? 0) }}</b><span><span class="mi-dot {{ (int) ($counts['done'] ?? 0) > 0 ? 'mi-dot--ok' : '' }}" aria-hidden="true"></span>Done</span></div>
        <div class="mu-lg"><b>{{ (int) ($counts['failed'] ?? 0) }}</b><span><span class="mi-dot {{ (int) ($counts['failed'] ?? 0) > 0 ? 'mi-dot--bad' : '' }}" aria-hidden="true"></span>Failed</span></div>
        <div class="mu-lg"><b>{{ (int) ($counts['stalled'] ?? 0) }}</b><span><span class="mi-dot {{ (int) ($counts['stalled'] ?? 0) > 0 ? 'mi-dot--warn mi-dot--pulse' : '' }}" aria-hidden="true"></span>Stalled</span></div>
    </section>

    <nav class="mi-seg" aria-label="Filter by state">
        @foreach ($mdFilters as $key => $label)
            <a href="{{ route('admin.imaging.deployments', $key !== '' ? ['status' => $key] : []) }}" @if ($status === $key) aria-current="true" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($deployments->isEmpty())
        <div class="mi-empty mu-lg">
            <span class="mi-disc__cd" aria-hidden="true"></span>
            <h3>Nothing yet</h3>
            <p>Open an approved version on the Images page and choose Deploy, or capture a reference PC from an image's page.</p>
            <a class="mi-btn mi-btn--primary" href="{{ route('admin.imaging.index') }}">Windows images</a>
        </div>
    @else
        <ul class="mi-list mu-lg" data-imaging-deployment-list>
            @foreach ($deployments as $d)
                @php
                    $legs = [$d->created_at, $d->staged_at, $d->armed_at, $d->enrolled_at, $d->finished_at];
                    $lit = count(array_filter($legs));
                    $isOk = $d->status === 'done';
                    $isBad = in_array($d->status, ['failed', 'stalled'], true);
                @endphp
                <li class="mi-row" style="--i: {{ $loop->index }}" data-imaging-deployment="{{ $d->id }}" data-status="{{ $d->status }}">
                    <div>
                        <a class="mi-row__host" href="{{ route('admin.imaging.deployments.show', $d) }}">{{ $d->device?->hostname ?? 'deleted PC' }}</a>
                        @if ($d->pilot)<small>pilot</small>@endif
                    </div>
                    <div>{{ $d->kind === 'capture' ? 'Capture' : ($d->version?->image?->name.' v'.$d->version?->version) }}</div>
                    <div>
                        @include('admin.imaging.partials.status-dot', ['status' => $d->status])
                        <div class="mi-track {{ $isOk ? 'is-ok' : '' }} {{ $isBad ? 'is-bad' : '' }}" aria-hidden="true">
                            @foreach ($legs as $leg)<i class="{{ $leg ? 'is-on' : '' }} {{ $isBad && $loop->iteration === $lit ? 'is-end' : '' }}" style="--k: {{ $loop->index }}"></i>@endforeach
                        </div>
                        @if ($d->error)<small class="mi-row__err">{{ \Illuminate\Support\Str::limit($d->error, 140) }}</small>@endif
                    </div>
                    <div><small>{{ $d->created_at?->format('Y-m-d H:i') }}</small>@if ($d->scheduled_at)<small>starts {{ $d->scheduled_at->format('Y-m-d H:i') }}</small>@endif</div>
                    <div><a class="mi-btn mi-btn--sm" href="{{ route('admin.imaging.deployments.show', $d) }}">Details</a></div>
                </li>
            @endforeach
        </ul>
        <div class="mi-pager">{{ $deployments->links() }}</div>
    @endif
</div>
