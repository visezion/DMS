<x-admin-layout title="AI helpers" heading="AI helpers">
    @php
        // An option holds plain text only, so its words are translated here; the option itself is then left alone by the page translator.
        $statusWord = fn (?string $word): string => app(\App\Support\UiTextLocalizer::class)->translatePlain(\App\Support\AutomationLabels::status($word), app()->getLocale())['text'];
    @endphp
    <div data-al-classic><x-ui.page-header title="AI helpers" description="Optional AI that only suggests" help="Optional. They summarize, explain and draft. They only propose: they cannot run, approve or publish anything, and they never see passwords or keys." icon="sparkles">
        <x-ui.button :href="route('admin.integrations.index')" icon="plug">AI model settings</x-ui.button>
    </x-ui.page-header></div>
    {{-- Modern view: the assistant console (head, status lens, skill picker, one composer at a time, the answer as a reply). The forms stay the classic ones. --}}
    <div class="al-wrap" style="display:contents">
    @include('partials.modern-desk.automation-leftovers', ['part' => 'ai'])
    @if ($errors->any())<x-ui.alert tone="danger" data-errors>@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif

    @php
        $aiTone = $ai['mode'] === 'rule_based' ? 'neutral' : 'success';
        $licTone = ['green' => 'success', 'amber' => 'warning', 'red' => 'danger'];
    @endphp
    <div data-ai-status>
        <span class="mu-only al-orb" data-mode="{{ $ai['mode'] }}"><x-icon name="sparkles" :size="22" /></span>
        <p class="mb-1 flex items-center gap-2 font-semibold"><x-icon name="sparkles" :size="16" /><span>{{ $ai['label'] }}</span></p>
        @if ($ai['mode'] === 'rule_based')
            <p class="text-sm" style="color:var(--ds-text-2)">No AI model is connected, so the helpers answer from fixed rules and templates. Add one under Settings, Integrations, "AI model" (Ollama, llama.cpp, vLLM or any OpenAI-compatible server).</p>
        @else
            <p class="text-sm" style="color:var(--ds-text-2)">Provider: {{ $ai['provider'] }}. Prompts contain only the data of this organization, trimmed and scrubbed of secrets. Every call is audited.</p>
        @endif
        @if ($ai['licence'])
            <p class="mt-3 flex flex-wrap items-center gap-2 text-sm" data-licence><x-ui.badge :tone="$licTone[$ai['licence']['level']] ?? 'neutral'" :label="$ai['licence']['level']" />
                <strong>{{ $ai['licence']['family'] }}</strong> ({{ $ai['licence']['licence'] }}): {{ $ai['licence']['note'] }}</p>
            <p class="mt-1 text-xs" style="color:var(--ds-muted)">Guidance, not legal advice. DMS ships no model weights; you download the model and accept its license.</p>
        @endif
    </div>

    @if ($result)
        <x-ui.card title="Result" icon="sparkles" data-ai-result>
            @php $answerEnglishOnly = app()->getLocale() !== 'en'; @endphp
            <p class="text-xs font-semibold uppercase" style="color:var(--ds-accent-text)"><span>{{ $result['mode'] === 'ai' ? 'AI proposal (not applied)' : 'Rule-based answer' }}</span>@if ($result['model'])<span>, </span><span translate="no">{{ $result['model'] }}</span>@endif</p>
            <p class="mt-2 whitespace-pre-line text-sm" @if ($answerEnglishOnly) lang="en" translate="no" @endif data-ai-answer>{{ $result['text'] }}</p>
            @if ($answerEnglishOnly)<p class="mt-1 text-[11px]" style="color:var(--ds-muted)">Answers are written in English. The labels around them follow your language.</p>@endif
            @if (! empty($result['workflow_id']))<p class="mt-2 text-sm"><a class="underline" href="{{ route('admin.automation.workflows.show', $result['workflow_id']) }}">Open the draft to review it</a></p>@endif
            @if (! empty($result['comment_id']))<p class="mt-2 text-xs" style="color:var(--ds-muted)">Saved as an internal draft comment on the ticket. Only a person can publish it.</p>@endif
        </x-ui.card>
    @endif

    <div class="grid gap-4 md:grid-cols-2" data-al-forms>
        <form method="post" action="{{ route('admin.automation.ai.run', 'summarise-device') }}" class="min-w-0 " data-ai-form="summarise-device">@csrf
            <x-ui.card title="Summarize a device" icon="laptop" class="h-full">
            @if ($devices->isEmpty())
                <x-ui.empty title="No devices yet. Enrol a PC first." icon="inbox" data-ai-empty />
            @else
                <select name="device_id" class="ds-select" required>@foreach ($devices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select>
            @endif
            <x-ui.button type="submit" variant="primary" class="mt-3" :disabled="$devices->isEmpty()">Summarize</x-ui.button>
        </x-ui.card></form>
        <form method="post" action="{{ route('admin.automation.ai.run', 'explain-patch-run') }}" class="min-w-0 " data-ai-form="explain-patch-run">@csrf
            <x-ui.card title="Explain a patch run" icon="package" class="h-full">
            @if ($patchRuns->isEmpty())
                <x-ui.empty title="No patch runs yet. Start one under Updates, then come back here." icon="inbox" data-ai-empty />
            @else
                <select name="patch_run_id" class="ds-select" required>@foreach ($patchRuns as $r)<option value="{{ $r->id }}" translate="no">{{ $r->name }} ({{ $statusWord($r->status) }})</option>@endforeach</select>
            @endif
            <x-ui.button type="submit" variant="primary" class="mt-3" :disabled="$patchRuns->isEmpty()">Explain</x-ui.button>
        </x-ui.card></form>
        <form method="post" action="{{ route('admin.automation.ai.run', 'explain-run') }}" class="min-w-0 " data-ai-form="explain-run">@csrf
            <x-ui.card title="Explain a workflow run" icon="history" class="h-full">
            @if ($autoRuns->isEmpty())
                <x-ui.empty title="No workflow runs yet." icon="inbox" data-ai-empty />
            @else
                <select name="run_id" class="ds-select" required>@foreach ($autoRuns as $r)<option value="{{ $r->id }}" translate="no">{{ $r->definition['name'] ?? $statusWord('Workflow') }} ({{ $statusWord($r->status) }})</option>@endforeach</select>
            @endif
            <x-ui.button type="submit" variant="primary" class="mt-3" :disabled="$autoRuns->isEmpty()">Explain</x-ui.button>
        </x-ui.card></form>
        <form method="post" action="{{ route('admin.automation.ai.run', 'ticket-reply') }}" class="min-w-0 " data-ai-form="ticket-reply">@csrf
            <x-ui.card title="Draft a ticket reply" icon="ticket" class="h-full">
            @if ($tickets->isEmpty())
                <x-ui.empty title="No tickets yet." icon="inbox" data-ai-empty />
            @else
                <select name="ticket_id" class="ds-select" required>@foreach ($tickets as $t)<option value="{{ $t->id }}" translate="no">{{ $t->reference() }} {{ \Illuminate\Support\Str::limit($t->subject, 60) }}</option>@endforeach</select>
            @endif
            <x-ui.button type="submit" variant="primary" class="mt-3" :disabled="$tickets->isEmpty()">Draft reply</x-ui.button>
        </x-ui.card></form>
        @if ($can['edit'])
            <form method="post" action="{{ route('admin.automation.ai.run', 'suggest-workflow') }}" class="min-w-0 md:col-span-2" data-ai-form="suggest-workflow">@csrf
            <x-ui.card title="Suggest a workflow" icon="bot" class="h-full">
                <textarea name="goal" rows="2" maxlength="600" class="ds-textarea" placeholder="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('For example: tell me when a PC has been offline for more than 3 days', app()->getLocale())['text'] }}" required></textarea>
                <p class="ds-help">Creates a draft only. You review it and publish it yourself.</p>
                <x-ui.button type="submit" variant="primary" class="mt-3" icon="sparkles">Create a draft</x-ui.button>
            </x-ui.card></form>
        @endif
    </div>
    </div>
</x-admin-layout>
