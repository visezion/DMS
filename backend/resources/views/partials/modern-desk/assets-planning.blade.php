{{--
    Modern view, Assets > Replacement planning ("the forecast board"): the thresholds are a settings sheet with an iOS switch; the computers
    that meet them are a column of cards with their reasons as chips, and the ones that cannot be judged yet wait in a muted tray. Included by
    admin/assets/register/planning.blade.php; reads $thresholds, $plan and $can from that view. Same form (route, field names, CSRF) and
    links; the classic sections stay in the page (data-apl-classic) and are hidden here.
--}}
@php
    $apFlagged = $plan->filter(fn ($p) => $p['reasons'] !== []);
    $apUnknown = $plan->filter(fn ($p) => $p['reasons'] === [] && $p['unknown'] !== []);
@endphp
<section class="mu-only mu-ak mu-apl" data-mu-desk="assets-planning" aria-label="Replacement planning">
    <header class="mu-apl-head" style="--i: 0">
        <p class="mu-ak-eyebrow">Replacement planning</p>
        <h2 class="mu-ak-title">Computers due for replacement</h2>
        <p class="mu-ak-sub">Lists computers that meet the thresholds you set. DMS ships with no thresholds: a rule you leave empty is not applied. Assets without the needed data are marked unknown instead of being guessed.</p>
    </header>

    <div class="mu-apl-cols">
        <article class="mu-ak-glass mu-lg mu-apl-card" style="--i: 1">
            <h3>Thresholds</h3>
            @if ($can['manage'])
                <form method="post" action="{{ route('admin.assets.planning.save') }}" class="mu-apl-form" data-mu-planning-form>
                    @csrf
                    <label class="mu-ak-field"><span>Older than (years)</span><input class="@error('max_age_years') is-invalid @enderror" type="number" step="0.5" min="0" name="max_age_years" value="{{ old('max_age_years', $thresholds['max_age_years']) }}"><x-ui.field-error name="max_age_years" /></label>
                    <label class="mu-ak-field"><span>Warranty ends within (days)</span><input class="@error('warranty_within_days') is-invalid @enderror" type="number" min="0" name="warranty_within_days" value="{{ old('warranty_within_days', $thresholds['warranty_within_days']) }}"><x-ui.field-error name="warranty_within_days" /></label>
                    <label class="mu-ak-field"><span>Less RAM than (GB)</span><input class="@error('min_ram_gb') is-invalid @enderror" type="number" min="0" name="min_ram_gb" value="{{ old('min_ram_gb', $thresholds['min_ram_gb']) }}"><x-ui.field-error name="min_ram_gb" /></label>
                    <label class="mu-ak-field"><span>Less disk than (GB)</span><input class="@error('min_disk_gb') is-invalid @enderror" type="number" min="0" name="min_disk_gb" value="{{ old('min_disk_gb', $thresholds['min_disk_gb']) }}"><x-ui.field-error name="min_disk_gb" /></label>
                    <label class="mu-ak-field"><span>License expiry warning (days)</span><input class="@error('license_warn_days') is-invalid @enderror" type="number" min="0" name="license_warn_days" value="{{ old('license_warn_days', $thresholds['license_warn_days']) }}"><x-ui.field-error name="license_warn_days" /></label>
                    <label class="mu-apl-switch"><input type="checkbox" name="flag_expired_warranty" value="1" @checked($thresholds['flag_expired_warranty'])><i aria-hidden="true"></i> <span>Flag warranties that already ended</span></label>
                    <button class="mu-ak-btn mu-ak-btn--primary" type="submit">Save thresholds</button>
                </form>
            @else
                <p class="mu-ak-sub">Only people with the Manage assets permission can change thresholds.</p>
            @endif
        </article>

        <div class="mu-apl-right">
            <article class="mu-ak-glass mu-lg mu-apl-card" style="--i: 2" data-mu-replacement-plan>
                <h3><span>Candidates</span> <small translate="no">{{ $apFlagged->count() }}</small></h3>
                @if ($apFlagged->isEmpty())
                    <div class="mu-ak-empty"><x-icon name="circle-check" :size="30" /><strong>Nothing meets the thresholds</strong><p>Set at least one threshold above, or no computer is affected by the ones set.</p></div>
                @else
                    <ul class="mu-apl-list">
                        @foreach ($apFlagged as $p)
                            <li class="mu-apl-item" style="--k: {{ min($loop->index, 20) }}">
                                <a href="{{ route('admin.assets.register.show', ['assetId' => $p['asset']->id]) }}"><b translate="no">{{ $p['asset']->asset_tag }}</b> <span translate="no">{{ $p['asset']->name }}</span></a>
                                @if ($p['asset']->assigned_label)<small><x-icon name="user" :size="12" /> <span translate="no">{{ $p['asset']->assigned_label }}</span></small>@endif
                                <span class="mu-apl-why">@foreach ($p['reasons'] as $reason)<span class="mu-ak-pill"><i class="mu-ak-dot" data-s="warn"></i> <span>{{ $reason }}</span></span>@endforeach</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </article>
            @if ($apUnknown->isNotEmpty())
                <article class="mu-ak-glass mu-lg mu-apl-card" style="--i: 3">
                    <h3><span>Cannot be judged yet</span> <small translate="no">{{ $apUnknown->count() }}</small></h3>
                    <ul class="mu-ak-group mu-apl-unk">
                        @foreach ($apUnknown->take(100) as $p)<li><span><b translate="no">{{ $p['asset']->asset_tag }}</b> <span translate="no">{{ $p['asset']->name }}</span></span><small><span>missing</span> @foreach ($p['unknown'] as $missing)<span>{{ $missing }}</span>@unless ($loop->last), @endunless @endforeach</small></li>@endforeach
                    </ul>
                </article>
            @endif
        </div>
    </div>
</section>

<style>
    html[data-ui="modern"] [data-apl-classic] { display: none !important; }
    html[data-ui="modern"] .mu-apl > header { display: grid; gap: 8px; max-width: 760px; }
    html[data-ui="modern"] .mu-apl-cols { display: grid; grid-template-columns: minmax(280px, 1fr) minmax(0, 1.5fr); gap: 16px; align-items: start; }
    html[data-ui="modern"] .mu-apl-right { display: grid; gap: 16px; min-width: 0; }
    html[data-ui="modern"] .mu-apl-card { display: grid; gap: 14px; border-radius: var(--lg-r-xl); align-content: start; }
    html[data-ui="modern"] .mu-apl-card h3 { font-size: 19px; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"] .mu-apl-card h3 small { font-size: 13px; color: var(--lg-text-3); margin-left: 6px; }
    html[data-ui="modern"] .mu-apl-form { display: grid; gap: 12px; }
    html[data-ui="modern"] .mu-apl-switch { display: flex; align-items: center; gap: 12px; font-size: 14px; cursor: pointer; position: relative; }
    html[data-ui="modern"] .mu-apl-switch input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    html[data-ui="modern"] .mu-apl-switch i { position: relative; flex: none; width: 46px; height: 28px; border-radius: 99px; background: rgba(255, 255, 255, .18); transition: background .3s var(--lg-spring); }
    html[data-ui="modern"] .mu-apl-switch i::after { content: ""; position: absolute; top: 3px; left: 3px; width: 22px; height: 22px; border-radius: 50%; background: #fff; box-shadow: 0 2px 6px rgba(0, 0, 0, .35); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-apl-switch input:checked + i { background: var(--lg-control-on); }
    html[data-ui="modern"] .mu-apl-switch input:checked + i::after { background: var(--lg-on-light, #0b0b0f); }
    html[data-ui="modern"] .mu-apl-switch input:checked + i::after { transform: translateX(18px); }
    html[data-ui="modern"] .mu-apl-switch input:focus-visible + i { outline: 2px solid #f5f5f7; outline-offset: 2px; }
    html[data-ui="modern"] .mu-apl-list { display: grid; gap: 10px; }
    html[data-ui="modern"] .mu-apl-item { display: grid; gap: 6px; padding: 12px 16px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .22); border: 1px solid var(--lg-sep); animation: mu-ak-rise .5s var(--lg-spring) backwards; animation-delay: calc(.2s + var(--k, 0) * 40ms); }
    html[data-ui="modern"] .mu-apl-item > a { font-size: 15px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-apl-item small, html[data-ui="modern"] .mu-apl-unk small { color: var(--lg-text-3); font-size: 12px; }
    html[data-ui="modern"] .mu-apl-why { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-apl-unk > li { flex-wrap: wrap; }
    @media (max-width: 900px) { html[data-ui="modern"] .mu-apl-cols { grid-template-columns: minmax(0, 1fr); } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-apl-item { animation: none; } html[data-ui="modern"] .mu-apl-switch i, html[data-ui="modern"] .mu-apl-switch i::after { transition: none; } }
</style>
