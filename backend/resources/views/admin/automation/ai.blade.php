<x-admin-layout title="AI helpers" heading="AI helpers">
    @php
        // An option holds plain text only, so its words are translated here; the option itself is then left alone by the page translator.
        $statusWord = fn (?string $word): string => app(\App\Support\UiTextLocalizer::class)->translatePlain(\App\Support\AutomationLabels::status($word), app()->getLocale())['text'];
        $lic = ['green' => 'bg-green-100 text-green-800', 'amber' => 'bg-amber-100 text-amber-800', 'red' => 'bg-red-100 text-red-800', 'unknown' => 'bg-slate-100 text-slate-700'];
    @endphp
    <x-ui.page-header title="AI helpers" description="Optional AI that only suggests" help="Optional. They summarise, explain and draft. They only propose: they cannot run, approve or publish anything, and they never see passwords or keys." icon="sparkles">
        <x-ui.button :href="route('admin.integrations.index')" icon="plug">AI model settings</x-ui.button>
    </x-ui.page-header>
    @if ($errors->any())<x-ui.alert tone="danger" data-errors>@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif

    <div class="mb-4 rounded-2xl border border-slate-200 bg-white p-4" data-ai-status>
        <p class="font-semibold">{{ $ai['label'] }}</p>
        @if ($ai['mode'] === 'rule_based')
            <p class="mt-1 text-sm text-slate-600">No AI model is connected, so the helpers answer from fixed rules and templates. Add one under Settings, Integrations, "AI model" (Ollama, llama.cpp, vLLM or any OpenAI-compatible server).</p>
        @else
            <p class="mt-1 text-sm text-slate-600">Provider: {{ $ai['provider'] }}. Prompts contain only the data of this organisation, trimmed and scrubbed of secrets. Every call is audited.</p>
        @endif
        @if ($ai['licence'])
            <p class="mt-2 text-sm" data-licence><span class="rounded-full px-2 py-0.5 text-xs {{ $lic[$ai['licence']['level']] ?? '' }}">{{ $ai['licence']['level'] }}</span>
                <strong>{{ $ai['licence']['family'] }}</strong> ({{ $ai['licence']['licence'] }}): {{ $ai['licence']['note'] }}</p>
            <p class="mt-1 text-xs text-slate-500">Guidance, not legal advice. DMS ships no model weights; you download the model and accept its licence.</p>
        @endif
    </div>

    @if ($result)
        <div class="mb-4 rounded-2xl border border-violet-200 bg-violet-50 p-4" data-ai-result>
            @php $answerEnglishOnly = app()->getLocale() !== 'en'; @endphp
            <p class="text-xs font-semibold uppercase text-violet-800"><span>{{ $result['mode'] === 'ai' ? 'AI proposal (not applied)' : 'Rule-based answer' }}</span>@if ($result['model'])<span>, </span><span translate="no">{{ $result['model'] }}</span>@endif</p>
            <p class="mt-2 whitespace-pre-line text-sm" @if ($answerEnglishOnly) lang="en" translate="no" @endif data-ai-answer>{{ $result['text'] }}</p>
            @if ($answerEnglishOnly)<p class="mt-1 text-[11px] text-slate-600">Answers are written in English. The labels around them follow your language.</p>@endif
            @if (! empty($result['workflow_id']))<p class="mt-2 text-sm"><a class="underline" href="{{ route('admin.automation.workflows.show', $result['workflow_id']) }}">Open the draft to review it</a></p>@endif
            @if (! empty($result['comment_id']))<p class="mt-2 text-xs text-slate-600">Saved as an internal draft comment on the ticket. Only a person can publish it.</p>@endif
        </div>
    @endif

    <div class="grid gap-4 md:grid-cols-2">
        <form method="post" action="{{ route('admin.automation.ai.run', 'summarise-device') }}" class="rounded-2xl border border-slate-200 bg-white p-4" data-ai-form="summarise-device">@csrf
            <h3 class="font-semibold">Summarise a device</h3>
            @if ($devices->isEmpty())
                <p class="mt-2 text-sm text-slate-500" data-ai-empty>No devices yet. Enrol a PC first.</p>
            @else
                <select name="device_id" class="mt-2 w-full rounded border border-slate-300 text-sm" required>@foreach ($devices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select>
            @endif
            <x-ui.button type="submit" class="mt-2" :disabled="$devices->isEmpty()">Summarise</x-ui.button>
        </form>
        <form method="post" action="{{ route('admin.automation.ai.run', 'explain-patch-run') }}" class="rounded-2xl border border-slate-200 bg-white p-4" data-ai-form="explain-patch-run">@csrf
            <h3 class="font-semibold">Explain a patch run</h3>
            @if ($patchRuns->isEmpty())
                <p class="mt-2 text-sm text-slate-500" data-ai-empty>No patch runs yet. Start one under Updates, then come back here.</p>
            @else
                <select name="patch_run_id" class="mt-2 w-full rounded border border-slate-300 text-sm" required>@foreach ($patchRuns as $r)<option value="{{ $r->id }}" translate="no">{{ $r->name }} ({{ $statusWord($r->status) }})</option>@endforeach</select>
            @endif
            <x-ui.button type="submit" class="mt-2" :disabled="$patchRuns->isEmpty()">Explain</x-ui.button>
        </form>
        <form method="post" action="{{ route('admin.automation.ai.run', 'explain-run') }}" class="rounded-2xl border border-slate-200 bg-white p-4" data-ai-form="explain-run">@csrf
            <h3 class="font-semibold">Explain a workflow run</h3>
            @if ($autoRuns->isEmpty())
                <p class="mt-2 text-sm text-slate-500" data-ai-empty>No workflow runs yet.</p>
            @else
                <select name="run_id" class="mt-2 w-full rounded border border-slate-300 text-sm" required>@foreach ($autoRuns as $r)<option value="{{ $r->id }}" translate="no">{{ $r->definition['name'] ?? $statusWord('Workflow') }} ({{ $statusWord($r->status) }})</option>@endforeach</select>
            @endif
            <x-ui.button type="submit" class="mt-2" :disabled="$autoRuns->isEmpty()">Explain</x-ui.button>
        </form>
        <form method="post" action="{{ route('admin.automation.ai.run', 'ticket-reply') }}" class="rounded-2xl border border-slate-200 bg-white p-4" data-ai-form="ticket-reply">@csrf
            <h3 class="font-semibold">Draft a ticket reply</h3>
            @if ($tickets->isEmpty())
                <p class="mt-2 text-sm text-slate-500" data-ai-empty>No tickets yet.</p>
            @else
                <select name="ticket_id" class="mt-2 w-full rounded border border-slate-300 text-sm" required>@foreach ($tickets as $t)<option value="{{ $t->id }}" translate="no">{{ $t->reference() }} {{ \Illuminate\Support\Str::limit($t->subject, 60) }}</option>@endforeach</select>
            @endif
            <x-ui.button type="submit" class="mt-2" :disabled="$tickets->isEmpty()">Draft reply</x-ui.button>
        </form>
        @if ($can['edit'])
            <form method="post" action="{{ route('admin.automation.ai.run', 'suggest-workflow') }}" class="rounded-2xl border border-slate-200 bg-white p-4 md:col-span-2" data-ai-form="suggest-workflow">@csrf
                <h3 class="font-semibold">Suggest a workflow</h3>
                <textarea name="goal" rows="2" maxlength="600" class="mt-2 w-full rounded border border-slate-300 text-sm" placeholder="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('For example: tell me when a PC has been offline for more than 3 days', app()->getLocale())['text'] }}" required></textarea>
                <p class="mt-1 text-xs text-slate-500">Creates a draft only. You review it and publish it yourself.</p>
                <x-ui.button type="submit" class="mt-2">Create a draft</x-ui.button>
            </form>
        @endif
    </div>
</x-admin-layout>
