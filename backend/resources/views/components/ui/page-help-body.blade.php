@props(['entry'])
@php
    $sections = [
        'actions' => 'What you can do here',
        'sees' => 'What you see',
        'know' => 'Good to know',
    ];
    $related = \App\Support\PageHelp::related($entry);
@endphp
@if (! empty($entry['purpose']))
    <div data-help-section="purpose">
        <h3>What this page is for</h3>
        <p>{{ $entry['purpose'] }}</p>
    </div>
@endif
@foreach ($sections as $key => $heading)
    @if (! empty($entry[$key]))
        <div data-help-section="{{ $key }}">
            <h3>{{ $heading }}</h3>
            <ul>@foreach ((array) $entry[$key] as $item)<li>{{ $item }}</li>@endforeach</ul>
        </div>
    @endif
@endforeach
@php $helpVideo = \App\Support\Docs\TutorialVideos::forRoute(request()->route()?->getName()); @endphp
@if ($helpVideo !== null && \Illuminate\Support\Facades\Route::has('admin.docs'))
    <div data-help-section="video">
        <h3>Video tutorial</h3>
        <p><a href="{{ route('admin.docs') }}#video-{{ $helpVideo['id'] }}" data-help-video><x-icon name="play" :size="14" /> <span>Watch the video</span></a> <span class="text-slate-500">{{ $helpVideo['title'] }}</span></p>
    </div>
@endif
@if ($related !== [])
    <div data-help-section="related">
        <h3>Related</h3>
        <ul>@foreach ($related as [$label, $url])<li><a href="{{ $url }}">{{ $label }}</a></li>@endforeach</ul>
    </div>
@endif
