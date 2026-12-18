{{--
    Modern view, Imaging > Windows images: "The image shelf". The setup checklist is a pipeline of steps (one small mark each; the next step is the
    only lit one), the images are discs on a shelf (the disc turns when you hover it) with the latest and the approved version at a glance.
    Reads the same $images, $versionsByImage, $setup, $setupSummary and $pendingFiles as the classic page, which stays underneath (hidden by data-img-classic).
--}}
@php
    $miDone = (int) $setupSummary['done'];
    $miTotal = max(1, (int) $setupSummary['total']);
    $miAll = $setupSummary['done'] === $setupSummary['total'];
    $miApproved = $versionsByImage->sum(fn ($v) => collect($v)->where('status', 'approved')->count());
    $miNext = $setupSummary['next']['key'] ?? null;
    $miMark = ['draft' => 'warn', 'approved' => 'ok', 'retired' => 'idle'];
@endphp
<div class="mu-only space-y-5" data-img-modern="index">
    <section class="mi-pipe mu-lg" aria-label="Setup checklist" data-mi-pipe>
        <div class="mi-pipe__top">
            <div>
                <h2 class="mi-pipe__title">Setup checklist</h2>
                <p class="mi-pipe__sum"><strong>{{ $setupSummary['done'] }} of {{ $setupSummary['total'] }} steps done.</strong>
                    @if ($setupSummary['next']) Next: {{ $setupSummary['next']['title'] }}. @else Imaging is set up; the optional checks below improve it. @endif</p>
            </div>
        </div>
        <div class="mi-pipe__bar" role="progressbar" aria-label="Setup steps done" aria-valuemin="0" aria-valuemax="{{ $miTotal }}" aria-valuenow="{{ $miDone }}"><i style="--p: {{ round($miDone / $miTotal * 100) }}%"></i></div>
        <ol class="mi-steps" data-imaging-setup-steps>
            @foreach ($setup as $step)
                @php $isNext = $miNext === $step['key']; @endphp
                <li class="mi-step" style="--i: {{ $loop->index }}" data-imaging-setup-step="{{ $step['key'] }}" data-done="{{ $step['done'] ? '1' : '0' }}" @if ($isNext) data-next="1" @endif>
                    <span class="mi-step__node"><span class="mi-dot {{ $step['done'] ? 'mi-dot--ok' : ($isNext ? 'mi-dot--warn mi-dot--pulse' : '') }}" aria-hidden="true"></span></span>
                    <div class="mi-step__body">
                        <p class="mi-step__title">{{ $step['title'] }}@if ($step['optional']) <span class="mi-step__opt">(optional)</span>@endif</p>
                        <p class="mi-step__detail">{{ $step['detail'] }}</p>
                        @if (! $step['done'] && $step['url'])
                            <a class="mi-btn mi-btn--sm {{ $isNext ? 'mi-btn--primary' : '' }}" href="{{ $step['url'] }}">{{ $step['action'] }}</a>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    </section>

    <section aria-label="Images" data-mi-shelf>
        <div class="mi-shelf__head">
            <h2>Images</h2>
            <p class="mi-stat">
                <span><b>{{ $images->count() }}</b>Images</span>
                <span><b>{{ $miApproved }}</b>Approved versions</span>
                <span><b>{{ $pendingFiles->count() }}</b>Image files not used yet</span>
            </p>
        </div>
        @if ($images->isEmpty())
            <div class="mi-empty mu-lg">
                <span class="mi-disc__cd" aria-hidden="true"></span>
                <h3>No images yet</h3>
                <p>Create an image below, then add its first version from a WIM file (for example install.wim from Windows installation media).</p>
                @if ($canManage)<a class="mi-btn mi-btn--primary" href="#create-image">Create an image</a>@endif
            </div>
        @else
            <div class="mi-discs" data-imaging-images>
                @foreach ($images as $image)
                    @php
                        $versions = $versionsByImage->get($image->id, collect());
                        $latest = $versions->first();
                        $approved = $versions->firstWhere('status', 'approved');
                    @endphp
                    <a class="mi-disc mu-lg" style="--i: {{ $loop->index }}" href="{{ route('admin.imaging.show', $image) }}" data-imaging-image="{{ $image->id }}" @if (! $approved) data-empty="1" @endif>
                        <span class="mi-disc__cd" aria-hidden="true"></span>
                        <p class="mi-disc__name">{{ $image->name }}</p>
                        <p class="mi-disc__sub">{{ $image->architecture }}@if ($image->description) &middot; {{ $image->description }}@endif</p>
                        <div class="mi-disc__meta">
                            @if ($latest)
                                <span class="mi-chip"><span class="mi-dot {{ ($miMark[$latest->status] ?? 'idle') !== 'idle' ? 'mi-dot--'.$miMark[$latest->status] : '' }}" aria-hidden="true"></span>v{{ $latest->version }} {{ $latest->status }}</span>
                                @if ($approved && $approved->id !== $latest->id)<span>Approved v{{ $approved->version }}</span>@endif
                                @if ($latest->os_build)<span>{{ $latest->edition_id }} {{ $latest->os_build }}</span>@endif
                            @else
                                <span>none</span>
                            @endif
                            <span style="margin-left:auto">{{ $image->versions_count }} Versions</span>
                        </div>
                    </a>
                @endforeach
            </div>
        @endif
    </section>
</div>
