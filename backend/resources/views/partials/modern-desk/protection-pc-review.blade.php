{{--
    Modern view, Workstation Protection > Review: the "Confirmation sheet". The classic "affected devices" card is hidden (the same count,
    description and device names are in the sheet header). Skipped list, impact warning, every field, the reason, the delivery options,
    the password confirmation and the confirm / cancel buttons stay exactly as they are, re-skinned as glass; the confirm row sticks to the
    bottom. Uses the page's $op, $count, $payload, $noun, $skipped, $allSkipped.
--}}
@php
    $pdTone = $op->tone === 'danger' ? 'bad' : ($op->tone === 'caution' ? 'warn' : 'maint');
@endphp
@include('partials.modern-desk.protection-pc-base')

<section class="mu-only mu-pd mu-pd-review" data-mu-pd="review" aria-label="Review: {{ $op->label }}">
    <div class="mu-pd-hero mu-lg" data-state="{{ $pdTone }}">
        <p class="mu-pd-eyebrow">Check before confirming</p>
        <div class="rv-head">
            <h1 class="mu-pd-title">{{ $op->label }}</h1>
            <div class="rv-count" data-pd-target-count><b translate="no">{{ number_format($count) }}</b><span>{{ $noun }}</span></div>
        </div>
        <p class="mu-pd-sub">{{ $payload['description'] }}</p>
        <p class="rv-sample">
            @foreach ($payload['sample'] as $device)
                <span class="mu-pd-btn" translate="no">{{ $device['hostname'] ?? $device['id'] }}</span>
            @endforeach
            @if ($count > count($payload['sample']))
                <em>and {{ number_format($count - count($payload['sample'])) }} more</em>
            @endif
        </p>
        <p class="rv-safe"><i class="mu-pd-dot"></i>Nothing has been sent yet. Check which devices are affected and what will happen, then confirm.</p>
    </div>
</section>

<style>
    html[data-ui="modern"] .rv-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 14px; }
    html[data-ui="modern"] .rv-count { display: grid; justify-items: end; line-height: 1; }
    html[data-ui="modern"] .rv-count b { font-size: clamp(2.6rem, 6vw, 4rem); font-weight: 780; letter-spacing: -.05em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .rv-count span { margin-top: 4px; font-size: 12px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .rv-sample { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 16px 0 0; }
    html[data-ui="modern"] .rv-sample .mu-pd-btn { min-height: 30px; padding: 0 14px; font-size: 13px; cursor: default; }
    html[data-ui="modern"] .rv-sample em { font-style: normal; font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"] .rv-safe { display: flex; align-items: center; gap: 10px; margin: 18px 0 0; padding: 10px 14px; border-radius: var(--lg-r-sm); background: rgba(0, 0, 0, .25); border: 1px solid var(--lg-sep); font-size: 13.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .rv-safe .mu-pd-dot { --pd-c: var(--lg-ok); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-review) #review-form > div.flex { position: sticky; bottom: 14px; z-index: 20; padding: 12px 16px; border-radius: 999px; background: var(--lg-fill), rgba(14, 14, 18, .82); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), 0 18px 44px rgba(0, 0, 0, .45); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-review) [data-review-impact] { border-left: 3px solid var(--lg-warn); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-review) [data-review-skipped] { border-left: 3px solid var(--lg-warn); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-review) #review-form .pr-btn-danger { background: #fecdd3; color: #4c0519; border-color: transparent; }
    @media (max-width: 700px) { html[data-ui="modern"] .protection-shell:has(.mu-pd-review) #review-form > div.flex { border-radius: var(--lg-r-lg); } }
</style>
