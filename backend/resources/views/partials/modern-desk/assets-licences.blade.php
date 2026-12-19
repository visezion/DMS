{{--
    Modern view, Assets > Software licenses ("the license wallet"): every license is a glass card in a wallet, with a seat ring (installed
    against owned), the expiry and the state; a card flips open to edit or delete it. Below, a card-shaped sheet to add one, and the installed
    titles as a ranked list with bars. Included by admin/assets/register/licences.blade.php; reads $compliance, $can, $titles, $titleCount and
    $devices from that view, nothing extra. The forms keep their routes, field names, the password-type key field and the delete confirmation.
    The classic table and sections stay in the page (data-alic-classic) and are hidden here.
--}}
@php
    $alState = ['compliant' => ['ok', 'compliant'], 'over' => ['bad', 'more installs than seats'], 'expired' => ['bad', 'expired'], 'expiring' => ['warn', 'expiring soon']];
    $alMax = max(1, (int) collect($titles)->max('installs'));
    $alCounts = collect($compliance)->countBy(fn ($r) => $r['status']);
@endphp
<section class="mu-only mu-ak mu-alic" data-mu-desk="assets-licences" aria-label="Software licenses">
    <header class="mu-alic-head" style="--i: 0">
        <div>
            <p class="mu-ak-eyebrow">Software and licenses</p>
            <h2 class="mu-ak-title">License wallet</h2>
            <p class="mu-ak-sub">Installs versus licenses</p>
        </div>
        <div class="mu-alic-sum">
            @foreach ($alState as $k => [$tone, $lab])
                @if (($alCounts[$k] ?? 0) > 0)<span class="mu-ak-pill"><i class="mu-ak-dot" data-s="{{ $tone }}"></i> <b translate="no">{{ $alCounts[$k] }}</b> <span>{{ $lab }}</span></span>@endif
            @endforeach
            @if ($can['manage'])<a class="mu-ak-btn mu-ak-btn--primary" href="#mu-alic-add"><x-icon name="plus" :size="15" /> <span>Add a license</span></a>@endif
        </div>
    </header>

    <div class="mu-alic-wallet" data-mu-license-wallet>
        @forelse ($compliance as $row)
            @php
                $l = $row['license'];
                [$tone, $lab] = $alState[$row['status']] ?? ['', $row['status']];
                $seats = (int) $row['seats'];
                $inst = (int) $row['installed'];
                $pct = $seats > 0 ? min(100, (int) round(100 * $inst / $seats)) : ($inst > 0 ? 100 : 0);
            @endphp
            <article class="mu-alic-card mu-lg" style="--i: {{ min($loop->index, 12) + 1 }}" data-license-row data-license-state="{{ $row['status'] }}" data-tone="{{ $tone }}">
                <div class="mu-alic-card__top">
                    <span class="mu-alic-chip" aria-hidden="true"></span>
                    <span class="mu-ak-pill"><i class="mu-ak-dot" data-s="{{ $tone }}"></i> <span>{{ $lab }}</span></span>
                </div>
                <div class="mu-alic-card__body">
                    <div class="mu-alic-ring" role="img" aria-label="{{ $inst }} / {{ $seats }}">
                        <svg viewBox="0 0 80 80" aria-hidden="true"><circle class="t" cx="40" cy="40" r="32" /><circle class="b" cx="40" cy="40" r="32" pathLength="100" stroke-dasharray="{{ $pct }} 100" /></svg>
                        <strong translate="no">{{ $inst }}<small>/{{ $seats }}</small></strong>
                    </div>
                    <div class="mu-alic-card__id">
                        <h3 translate="no">{{ $l->name }}</h3>
                        <p class="mu-ak-sub" translate="no">{{ $l->publisher }}</p>
                        <p class="mu-alic-match"><x-icon name="search" :size="12" /> <code translate="no">{{ $l->match_pattern }}</code></p>
                    </div>
                </div>
                <dl class="mu-alic-facts">
                    <div><dt>Installed</dt><dd translate="no">{{ $inst }}</dd></div>
                    <div><dt>Seats</dt><dd><span translate="no">{{ $seats }}</span>@if ($row['over_by'] > 0) <em><span>over by</span> <span translate="no">{{ $row['over_by'] }}</span></em>@endif</dd></div>
                    <div><dt>Expires</dt><dd translate="no">{{ $l->expires_at?->toDateString() ?? '-' }}</dd></div>
                    <div><dt>License key</dt><dd>@if ($l->license_key !== null)<span translate="no">...{{ substr($l->license_key, -4) }}</span>@else<span>-</span>@endif</dd></div>
                </dl>
                @if ($can['manage'])
                    <details class="mu-alic-edit">
                        <summary class="mu-ak-btn mu-ak-btn--sm"><x-icon name="pencil" :size="13" /> <span>Edit</span></summary>
                        <form method="post" action="{{ route('admin.assets.licences.update', ['licenseId' => $l->id]) }}" class="mu-alic-form">
                            @csrf
                            <label class="mu-ak-field"><span>Name</span><input name="name" value="{{ $l->name }}" required maxlength="190"></label>
                            <label class="mu-ak-field"><span>Publisher</span><input name="publisher" value="{{ $l->publisher }}" maxlength="190" placeholder="Publisher"></label>
                            <label class="mu-ak-field"><span>Installed title contains</span><input name="match_pattern" value="{{ $l->match_pattern }}" required maxlength="190"></label>
                            <label class="mu-ak-field"><span>Seats</span><input type="number" name="seats" value="{{ $l->seats }}" min="0" required></label>
                            <label class="mu-ak-field"><span>Expires</span><input type="date" name="expires_at" value="{{ $l->expires_at?->toDateString() }}"></label>
                            <label class="mu-ak-field"><span>Supplier</span><input name="supplier" value="{{ $l->supplier }}" maxlength="190" placeholder="Supplier"></label>
                            <label class="mu-ak-field mu-alic-wide"><span>License key</span><input type="password" name="license_key" autocomplete="new-password" placeholder="New key (empty keeps the stored one)" maxlength="2000"></label>
                            <label class="mu-alic-check"><input type="checkbox" name="clear_key" value="1"> <span>Remove the stored key</span></label>
                            <button class="mu-ak-btn mu-ak-btn--primary" type="submit">Save</button>
                        </form>
                        <form method="post" action="{{ route('admin.assets.licences.delete', ['licenseId' => $l->id]) }}" onsubmit="return confirm('Delete this license record? The installed software stays.');">@csrf<button class="mu-ak-btn mu-ak-btn--sm" type="submit"><x-icon name="trash-2" :size="13" /> <span>Delete</span></button></form>
                    </details>
                @endif
            </article>
        @empty
            <div class="mu-ak-empty mu-lg" style="--i: 1">
                <x-icon name="shield-check" :size="34" />
                <strong>No licenses recorded</strong>
                <p>Add a license below to see how many devices have that software installed against the seats you hold.</p>
            </div>
        @endforelse
    </div>

    @if ($can['manage'])
        <article class="mu-ak-glass mu-lg mu-alic-add" id="mu-alic-add" style="--i: 2">
            <h3>Add a license</h3>
            <form method="post" action="{{ route('admin.assets.licences.store') }}" class="mu-alic-form mu-alic-form--add" data-mu-license-form>
                @csrf
                <label class="mu-ak-field"><span>Name</span><input class="@error('name') is-invalid @enderror" name="name" value="{{ old('name') }}" required maxlength="190"><x-ui.field-error name="name" /></label>
                <label class="mu-ak-field"><span>Publisher</span><input class="@error('publisher') is-invalid @enderror" name="publisher" value="{{ old('publisher') }}" maxlength="190"><x-ui.field-error name="publisher" /></label>
                <label class="mu-ak-field"><span>Installed title contains</span><input class="@error('match_pattern') is-invalid @enderror" name="match_pattern" value="{{ old('match_pattern') }}" required maxlength="190" placeholder="for example: office 365"><x-ui.field-error name="match_pattern" /></label>
                <label class="mu-ak-field"><span>Seats</span><input class="@error('seats') is-invalid @enderror" type="number" name="seats" value="{{ old('seats') }}" min="0" required><x-ui.field-error name="seats" /></label>
                <label class="mu-ak-field"><span>Expires</span><input class="@error('expires_at') is-invalid @enderror" type="date" name="expires_at" value="{{ old('expires_at') }}"><x-ui.field-error name="expires_at" /></label>
                <label class="mu-ak-field"><span>Supplier</span><input class="@error('supplier') is-invalid @enderror" name="supplier" value="{{ old('supplier') }}" maxlength="190"><x-ui.field-error name="supplier" /></label>
                <label class="mu-ak-field"><span>License key (stored encrypted, never shown in full again)</span><input class="@error('license_key') is-invalid @enderror" type="password" name="license_key" autocomplete="new-password" maxlength="2000"><x-ui.field-error name="license_key" /></label>
                <label class="mu-ak-field"><span>Cost</span><input class="@error('cost') is-invalid @enderror" type="number" step="0.01" min="0" name="cost" value="{{ old('cost') }}"><x-ui.field-error name="cost" /></label>
                <label class="mu-ak-field"><span>Invoice reference</span><input class="@error('invoice_ref') is-invalid @enderror" name="invoice_ref" value="{{ old('invoice_ref') }}" maxlength="120"><x-ui.field-error name="invoice_ref" /></label>
                <div class="mu-alic-wide"><button class="mu-ak-btn mu-ak-btn--primary" type="submit">Add license</button></div>
            </form>
        </article>
    @endif

    <article class="mu-ak-glass mu-lg" style="--i: 3" data-mu-installed-software>
        <h3>Installed software</h3>
        <p class="mu-ak-sub">{{ $titleCount }} title(s) on {{ $devices }} device(s). Showing the {{ $titles->count() }} most installed.</p>
        <ol class="mu-ak-group mu-alic-rank">
            @foreach ($titles as $t)
                <li style="--k: {{ min($loop->index, 25) }}">
                    <span class="mu-alic-rank__n"><b translate="no">{{ $t['name'] }}</b> <small translate="no">{{ $t['publisher'] }}</small></span>
                    <span class="mu-alic-rank__bar" aria-hidden="true"><i style="--w: {{ round(100 * (int) $t['installs'] / $alMax) }}%"></i></span>
                    <b class="mu-alic-rank__c" translate="no">{{ $t['installs'] }}</b>
                    <small class="mu-alic-rank__v" translate="no">{{ implode(', ', array_slice($t['versions'], 0, 3)) }}{{ count($t['versions']) > 3 ? ' ...' : '' }}</small>
                </li>
            @endforeach
        </ol>
    </article>
</section>

<style>
    html[data-ui="modern"] [data-alic-classic] { display: none !important; }
    html[data-ui="modern"] .mu-alic-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 14px; }
    html[data-ui="modern"] .mu-alic-sum { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    html[data-ui="modern"] .mu-alic-wallet { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 18px; }
    html[data-ui="modern"] .mu-alic-card { display: grid; gap: 14px; padding: 18px 20px; border-radius: var(--lg-r-xl); align-content: start; animation: mu-alic-deal .8s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 80ms); transition: transform .5s var(--lg-spring); }
    @keyframes mu-alic-deal { from { opacity: 0; transform: translateY(60px) rotate(-4deg) scale(.94); } }
    html[data-ui="modern"] .mu-alic-card:hover { transform: translateY(-5px); }
    html[data-ui="modern"] .mu-alic-card[data-tone="bad"] { border-color: rgba(251, 113, 133, .45); }
    html[data-ui="modern"] .mu-alic-card[data-tone="warn"] { border-color: rgba(251, 191, 36, .4); }
    html[data-ui="modern"] .mu-alic-card__top { display: flex; align-items: center; justify-content: space-between; }
    html[data-ui="modern"] .mu-alic-chip { width: 38px; height: 28px; border-radius: 7px; background: linear-gradient(135deg, rgba(255, 255, 255, .5), rgba(255, 255, 255, .15)); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .35); }
    html[data-ui="modern"] .mu-alic-card__body { display: flex; align-items: center; gap: 16px; }
    html[data-ui="modern"] .mu-alic-card__id { min-width: 0; display: grid; gap: 3px; }
    html[data-ui="modern"] .mu-alic-card__id h3 { font-size: 19px; font-weight: 700; letter-spacing: -.025em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-alic-match { display: flex; align-items: center; gap: 5px; font-size: 12px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-alic-match code { font-family: ui-monospace, Consolas, monospace; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-alic-ring { position: relative; width: 84px; height: 84px; flex: none; }
    html[data-ui="modern"] .mu-alic-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); fill: none; stroke-width: 7; stroke-linecap: round; }
    html[data-ui="modern"] .mu-alic-ring .t { stroke: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-alic-ring .b { stroke: #f4f4f5; animation: mu-alic-arc 1.1s var(--lg-spring) .3s backwards; }
    @keyframes mu-alic-arc { from { stroke-dasharray: 0 100; } }
    html[data-ui="modern"] .mu-alic-card[data-tone="ok"] .b { stroke: var(--lg-ok); }
    html[data-ui="modern"] .mu-alic-card[data-tone="warn"] .b { stroke: var(--lg-warn); }
    html[data-ui="modern"] .mu-alic-card[data-tone="bad"] .b { stroke: var(--lg-bad); }
    html[data-ui="modern"] .mu-alic-ring strong { position: absolute; inset: 0; display: grid; place-items: center; font-size: 19px; font-weight: 700; letter-spacing: -.03em; }
    html[data-ui="modern"] .mu-alic-ring small { font-size: 11px; font-weight: 500; color: var(--lg-text-3); margin-left: 1px; }
    html[data-ui="modern"] .mu-alic-facts { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 14px; padding-top: 12px; border-top: 1px dashed var(--lg-sep); font-size: 13px; }
    html[data-ui="modern"] .mu-alic-facts dt { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-alic-facts dd { font-weight: 600; }
    html[data-ui="modern"] .mu-alic-facts em { font-style: normal; color: var(--lg-bad); font-size: 12px; }
    html[data-ui="modern"] .mu-alic-edit { display: grid; gap: 10px; }
    html[data-ui="modern"] .mu-alic-edit > summary { list-style: none; justify-self: start; cursor: pointer; }
    html[data-ui="modern"] .mu-alic-edit > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .mu-alic-edit[open] > summary { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-alic-edit[open] > * { animation: mu-ak-rise .45s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-alic-form { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; align-items: end; }
    html[data-ui="modern"] .mu-alic-wide { grid-column: 1 / -1; }
    html[data-ui="modern"] .mu-alic-check { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-alic-add { display: grid; gap: 14px; scroll-margin-top: 90px; }
    html[data-ui="modern"] .mu-alic-add h3, html[data-ui="modern"] [data-mu-installed-software] h3 { font-size: 20px; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"] [data-mu-installed-software] { display: grid; gap: 12px; }
    html[data-ui="modern"] .mu-alic-rank > li { display: grid; grid-template-columns: minmax(0, 2fr) minmax(60px, 1.2fr) 44px minmax(0, 1fr); gap: 12px; }
    html[data-ui="modern"] .mu-alic-rank__n { display: grid; min-width: 0; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-alic-rank small { color: var(--lg-text-3); font-size: 12px; }
    html[data-ui="modern"] .mu-alic-rank__bar { height: 6px; border-radius: 99px; background: rgba(255, 255, 255, .1); overflow: hidden; }
    html[data-ui="modern"] .mu-alic-rank__bar i { display: block; height: 100%; width: var(--w); background: #d4d4d8; border-radius: inherit; transform-origin: 0 50%; animation: mu-ak-fill .9s var(--lg-spring) backwards; animation-delay: calc(.3s + var(--k, 0) * 30ms); }
    html[data-ui="modern"] .mu-alic-rank__c { text-align: right; }
    @media (max-width: 720px) {
        html[data-ui="modern"] .mu-alic-wallet { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-alic-rank > li { grid-template-columns: minmax(0, 1fr) 40px; }
        html[data-ui="modern"] .mu-alic-rank__bar { grid-column: 1 / -1; order: 3; }
        html[data-ui="modern"] .mu-alic-rank__v { display: none; }
    }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-alic * { animation: none !important; } html[data-ui="modern"] .mu-alic-card { animation: none; } }
</style>
