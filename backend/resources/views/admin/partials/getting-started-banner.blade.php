{{-- Overview: the setup banner, for admins who set the organization up, until the system is confirmed ready or the admin hides it. --}}
@php
    $gsUser = auth()->user();
    $gsNav = \App\Support\Navigation\NavContext::forRequest();
    $gsGuide = app(\App\Services\Setup\GettingStartedGuide::class);
    $gsState = ($gsUser && \App\Services\Setup\GettingStartedGuide::canManage($gsNav) && ! $gsGuide->bannerHidden($gsUser)) ? $gsGuide->build($gsUser, $gsNav) : null;
@endphp
@if ($gsState && in_array($gsState['readiness']['status'], ['not_ready', 'complete', 'regressed'], true))
    @php $gsNext = $gsState['summary']['next']; @endphp
    <x-ui.alert :tone="$gsState['readiness']['status'] === 'regressed' ? 'danger' : 'info'" class="mb-4" data-getting-started-banner="{{ $gsState['readiness']['status'] }}">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
                <p class="font-semibold">
                    @if ($gsState['readiness']['status'] === 'complete')
                        Every required setup step is done. Confirm on Getting started that the system is ready for production.
                    @elseif ($gsState['readiness']['status'] === 'regressed')
                        A setup step that production needs is no longer done.
                    @else
                        <span>Finish setting up DMS:</span> <span>{{ $gsState['summary']['required_done'] }} of {{ $gsState['summary']['required_total'] }} required steps done</span>
                    @endif
                </p>
                @if ($gsNext)<p class="mt-1 text-sm"><span>Next:</span> <span>{{ $gsNext['title'] }}</span></p>@endif
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <x-ui.button variant="primary" icon="list-checks" :href="route('admin.getting-started')">Continue setup</x-ui.button>
                <form method="POST" action="{{ route('admin.getting-started.banner') }}">@csrf<input type="hidden" name="hidden" value="1"><input type="hidden" name="from" value="dashboard"><x-ui.button type="submit" variant="ghost">Hide</x-ui.button></form>
            </div>
        </div>
    </x-ui.alert>
@endif
