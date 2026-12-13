@props(['compact' => false])
@php
    $health = app(\App\Services\Printing\PaperCutHealth::class)->build();
@endphp
<div {{ $attributes->merge(['class' => 'rounded-xl border p-3 text-sm '.($health['ok'] ? 'border-emerald-200 bg-emerald-50' : 'border-amber-200 bg-amber-50')]) }} data-papercut-health data-papercut-health-ok="{{ $health['ok'] ? '1' : '0' }}">
    <p class="font-semibold {{ $health['ok'] ? 'text-emerald-900' : 'text-amber-900' }}" data-papercut-health-summary>
        @if ($health['ok'])
            <span>PaperCut works end to end</span>
        @else
            <span>{{ $health['todo'] }} {{ $health['todo'] === 1 ? 'thing' : 'things' }} to finish</span>
        @endif
    </p>
    @if (! $health['ok'] && $health['next'])
        <p class="mt-1 text-xs text-slate-700" data-papercut-health-next><span>Next step:</span> <span>{{ $health['next']['label'] }}</span>@if (isset($health['next']['fix_url'])) <a class="underline" href="{{ $health['next']['fix_url'] }}">{{ $health['next']['fix_label'] }}</a>@endif</p>
    @endif
    <ul class="mt-2 space-y-1">
        @foreach ($health['checks'] as $c)
            <li class="flex items-start gap-2" data-papercut-health-row="{{ $c['key'] }}" data-ok="{{ $c['ok'] === null ? 'na' : ($c['ok'] ? '1' : '0') }}">
                <span class="mt-0.5 shrink-0 {{ $c['ok'] === true ? 'text-emerald-700' : ($c['ok'] === false ? 'text-rose-700' : 'text-slate-400') }}" aria-hidden="true">{{ $c['ok'] === true ? '✓' : ($c['ok'] === false ? '✗' : '–') }}</span>
                <span>
                    <span class="font-medium">{{ $c['label'] }}</span>
                    @unless ($compact)
                        <span class="text-slate-600">{{ $c['detail'] }}</span>
                        @if ($c['value'] !== '')<span class="text-slate-600" translate="no">{{ $c['value'] }}</span>@endif
                    @endunless
                    @if (isset($c['fix_url']) && $compact)<a class="underline" href="{{ $c['fix_url'] }}">{{ $c['fix_label'] }}</a>@elseif (isset($c['fix_url']))<a class="ml-1 underline" href="{{ $c['fix_url'] }}">{{ $c['fix_label'] }}</a>@endif
                </span>
            </li>
        @endforeach
    </ul>
</div>
