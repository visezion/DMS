@php
    $items = [
        ['route' => 'admin.intelligence.autonomous.decisions', 'label' => 'Decisions'],
        ['route' => 'admin.intelligence.autonomous.policies', 'label' => 'Policies'],
        ['route' => 'admin.intelligence.autonomous.mappings', 'label' => 'Mappings'],
        ['route' => 'admin.intelligence.autonomous.catalog', 'label' => 'Catalog'],
        ['route' => 'admin.intelligence.autonomous.simulate', 'label' => 'Simulation'],
    ];
    $advisorRemote = trim((string) config('autonomous_response.ai.driver', 'local')) === 'http'
        && trim((string) config('autonomous_response.ai.endpoint')) !== '';
    $autoTabItems = [];
    foreach ($items as $item) {
        $autoTabItems[] = ['label' => $item['label'], 'url' => route($item['route']), 'active' => request()->routeIs($item['route'].'*')];
    }
@endphp

<x-ui.page-header :title="$title ?? 'Autonomous Response'" :description="$short ?? 'Self-healing, experimental'" :help="$help ?? ($description ?? 'Policy-driven autonomous response for endpoints.')" icon="bot" eyebrow="Autonomous Response" />
@include('partials.modern-desk.intelligence-shell')
<div class="flex flex-wrap gap-2">
    <x-ui.badge tone="warning" label="Experimental" />
    @unless($advisorRemote)
        <x-ui.badge tone="neutral" label="Rule-based mode (no AI model configured)" />
    @endunless
</div>
<div data-ei-classic><x-ui.tabs label="Autonomous Response sections" :items="$autoTabItems" /></div>
