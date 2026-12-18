{{--
    Modern view, Imaging > one deployment: "The flight tracker". The computer's name large with its state, a five-leg track lit by the real timestamps,
    the facts (name given back, domain join, reason) and a dock with the same Cancel / Close forms (same routes, same confirmations) as the classic State card.
    Expects $deployment, $canDeploy and $timeline.
--}}
@php
    $mdBad = in_array($deployment->status, ['failed', 'stalled'], true);
    $mdLit = count(array_filter(array_map(fn ($t) => $t[1], $timeline)));
@endphp
<section class="mu-only mi-flight mu-lg" data-img-modern="deployment" aria-label="State">
    <div class="mi-flight__top">
        <div>
            @include('admin.imaging.partials.status-dot', ['status' => $deployment->status])
            <h2 class="mi-flight__host">{{ $deployment->device?->hostname ?? 'deleted PC' }}</h2>
            <p class="mi-flight__what">{{ $deployment->kind === 'capture' ? 'Capture into a new version' : $deployment->version?->image?->name.' v'.$deployment->version?->version }}@if ($deployment->pilot) (pilot)@endif</p>
        </div>
        @if ($canDeploy && in_array($deployment->status, \App\Models\Imaging\ImageDeployment::CANCELLABLE, true))
            <div class="mi-dock"><form method="POST" action="{{ route('admin.imaging.deployments.cancel', $deployment) }}" onsubmit="return confirm('Cancel this deployment? An armed PC is told to withdraw the re-image before it restarts.')">@csrf<button type="submit" class="mi-btn mi-btn--danger">Cancel</button></form></div>
        @elseif ($canDeploy && in_array($deployment->status, \App\Models\Imaging\ImageDeployment::CLOSABLE, true))
            <div class="mi-dock"><form method="POST" action="{{ route('admin.imaging.deployments.cancel', $deployment) }}" onsubmit="return confirm('Close this deployment without waiting for the PC? Do this after you checked the PC; it can then be re-imaged again.')">@csrf<button type="submit" class="mi-btn">Close</button></form></div>
        @endif
    </div>

    <ol class="mi-legs">
        @foreach ($timeline as [$label, $at])
            <li class="mi-leg {{ $at ? 'is-on' : '' }} {{ $at && $deployment->status === 'done' ? 'is-ok' : '' }} {{ $mdBad && $loop->iteration === $mdLit ? 'is-bad' : '' }}" style="--k: {{ $loop->index }}">
                <b>{{ $label }}</b>
                @if ($at)<time translate="no" datetime="{{ $at->toIso8601String() }}">{{ $at->format('Y-m-d H:i:s') }}</time>@else<time>not yet</time>@endif
            </li>
        @endforeach
    </ol>

    @if ($deployment->error)<p class="mi-note {{ $mdBad ? 'mi-note--bad' : '' }}">{{ $deployment->error }}</p>@endif

    <dl class="mi-facts">
        <div><dt>Computer name given back</dt><dd>{{ $deployment->computer_name }}</dd></div>
        <div><dt>Domain join</dt><dd>{{ $deployment->domain_join ? 'offline, with the existing computer account' : 'none (not joined before)' }}</dd></div>
        <div><dt>Reason</dt><dd>{{ $deployment->reason }}</dd></div>
    </dl>
</section>
