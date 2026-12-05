@php($ssoButtons = app(\App\Services\Identity\Sso\OidcLoginService::class)->buttons())
@if($ssoButtons !== [])
    <div class="pt-1 space-y-2" data-sso-buttons>
        <p class="text-center text-[11px] uppercase tracking-wide text-slate-400">or</p>
        @foreach($ssoButtons as $sso)
            <a href="{{ route('admin.sso.redirect', $sso['id']) }}" class="block w-full rounded-lg border border-slate-300 bg-white py-2.5 text-center text-sm font-semibold text-slate-800 hover:bg-slate-50">{{ $sso['label'] }}</a>
        @endforeach
    </div>
@endif
