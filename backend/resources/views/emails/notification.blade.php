{{-- Branded HTML alternative for notification e-mails. Inline styles only (mail clients ignore <style> and CSS variables); no remote fonts. --}}
@php
    $b = \App\Support\Branding::get();
    $logo = \App\Support\Branding::absoluteLogoUrl();
    $strong = $b['derived']['strong'];
    $onStrong = $b['derived']['on_strong'];
@endphp
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $subject }}</title></head>
<body style="margin:0;padding:16px;background:#f4f6f9;font-family:system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;color:#0f172a">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #dfe5ee;border-radius:8px">
    <tr><td style="padding:16px 20px;background:{{ $strong }};color:{{ $onStrong }};border-radius:8px 8px 0 0" data-brand-header>
        @if($logo)<img src="{{ $logo }}" alt="{{ $b['name'] }}" style="max-height:36px;max-width:180px;vertical-align:middle;background:#ffffff;border-radius:4px;padding:2px">@else<strong style="font-size:18px">{{ $b['name'] }}</strong>@endif
    </td></tr>
    <tr><td style="padding:20px">
        <h1 style="font-size:18px;margin:0 0 12px;color:#0f172a">{{ $title }}</h1>
        <div style="white-space:pre-wrap;font-size:14px;line-height:1.5;color:#1e293b">{{ $body }}</div>
        @if(trim((string) ($facts ?? '')) !== '')
            <div style="margin-top:16px;padding-top:12px;border-top:1px solid #dfe5ee;white-space:pre-wrap;font-size:12px;color:#475569">{{ $facts }}</div>
        @endif
    </td></tr>
    <tr><td style="padding:12px 20px;font-size:12px;color:#475569;border-top:1px solid #dfe5ee">Sent by {{ $b['name'] }}. This is an automatic message.</td></tr>
</table>
</body>
</html>
