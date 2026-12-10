<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ \App\Support\Branding::title('Asset labels') }}</title>
    @include('partials.branding-head')
    <style>
        body { font-family: Arial, Helvetica, sans-serif; margin: 12px; color: #000; background: #fff; }
        .bar { margin-bottom: 12px; font-size: 14px; }
        .grid { display: flex; flex-wrap: wrap; gap: 8px; }
        .label { width: 62mm; border: 1px dashed #666; padding: 3mm; page-break-inside: avoid; text-align: center; }
        .label svg { max-width: 100%; height: 14mm; }
        .tag { font-size: 14pt; font-weight: bold; letter-spacing: 1px; }
        .meta { font-size: 8pt; margin-top: 1mm; overflow-wrap: anywhere; }
        .org { font-size: 7pt; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 1mm; }
        .nobar { font-size: 9pt; color: #555; }
        @media print { .bar { display: none; } .label { border: 1px solid #999; } }
    </style>
</head>
<body>
    <div class="bar"><button type="button" onclick="window.print()">Print</button> {{ count($assets) }} label(s). Barcode type: Code 39 (letters, digits and - . $ / + % space).</div>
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
