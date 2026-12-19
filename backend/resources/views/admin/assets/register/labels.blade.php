<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ \App\Support\Branding::title('Asset labels') }}</title>
    @include('partials.branding-head')
    @include('partials.theme-init')
    <style>
        :root { color-scheme: light dark; --page:#f4f6f9; --ink:#0f172a; --muted:#475569; --line:#dfe5ee; --btn:#0369a1; --btn-ink:#fff; }
        html[data-theme="dark"] { --page:#0b1220; --ink:#e2eaf4; --muted:#b3c0d2; --line:#2a3a52; --btn:#38bdf8; --btn-ink:#06121f; }
        body { font-family: Arial, Helvetica, sans-serif; margin: 0; padding: 12px; color: var(--ink); background: var(--page); }
        .bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; margin-bottom: 12px; font-size: 14px; }
        .bar .note { color: var(--muted); flex: 1 1 18rem; }
        .btn { display: inline-block; padding: 8px 14px; border-radius: 8px; border: 1px solid var(--line); background: transparent; color: var(--ink); font: inherit; font-weight: 600; text-decoration: none; cursor: pointer; }
        .btn.primary { background: var(--btn); border-color: var(--btn); color: var(--btn-ink); }
        .sizes a { margin-left: 4px; font-size: 13px; }
        .sizes a.on { font-weight: 700; }
        .none { padding: 24px; border: 1px dashed var(--line); border-radius: 8px; color: var(--muted); }
        .grid { display: flex; flex-wrap: wrap; gap: 8px; }
        /* A label is paper: always black on white, also in the dark theme. */
        .label { width: {{ (int) $sizeWidth }}mm; border: 1px dashed #666; padding: 3mm; page-break-inside: avoid; text-align: center; background: #fff; color: #000; }
        .label svg { max-width: 100%; height: 14mm; }
        .tag { font-size: 14pt; font-weight: bold; letter-spacing: 1px; }
        .meta { font-size: 8pt; margin-top: 1mm; overflow-wrap: anywhere; }
        .org { font-size: 7pt; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 1mm; }
        .nobar { font-size: 9pt; color: #555; }
        @media print { body { background: #fff; padding: 0; margin: 12px; } .bar, .none { display: none; } .label { border: 1px solid #999; } }
    </style>
</head>
<body>
    <div class="bar" data-screen-only>
        <a class="btn" href="{{ route('admin.assets.register') }}">Back to register</a>
        <button type="button" class="btn primary" onclick="window.print()">Print</button>
        <span class="note"><span>{{ count($assets) }} {{ count($assets) === 1 ? 'label' : 'labels' }}.</span> <span>Barcode type: Code 39 (letters, digits and - . $ / + % space).</span>@if (($skipped ?? 0) > 0) <span data-labels-skipped>Retired and disposed assets are not printed: {{ $skipped }}.</span>@endif</span>
        @if (! empty($sizes))
            <span class="sizes"><span>Label size:</span>@foreach ($sizes as $name)<a class="{{ $name === $size ? 'on' : '' }}" href="{{ request()->fullUrlWithQuery(['size' => $name]) }}">{{ ucfirst($name) }}</a>@endforeach</span>
        @endif
    </div>
    @if ($assets === [])
        <p class="none" data-no-labels>No matching assets</p>
    @endif
    <div class="grid" data-labels>
        @foreach ($assets as $a)
            @php $svg = \App\Support\Code39::svg((string) $a->asset_tag, 60); @endphp
            <div class="label" data-label>
                <div class="org" data-brand-name>{{ \App\Support\Branding::get()['name'] }}</div>
                @if ($svg !== '') {!! $svg !!} @else <p class="nobar">This tag has characters a Code 39 barcode cannot carry; use the text.</p> @endif
                <div class="tag">{{ $a->asset_tag }}</div>
                <div class="meta">{{ $a->name }}@if ($a->serial_number) | S/N {{ $a->serial_number }}@endif</div>
            </div>
        @endforeach
    </div>
</body>
</html>
