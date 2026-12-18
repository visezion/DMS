@php($ssoButtons = app(\App\Services\Identity\Sso\OidcLoginService::class)->buttons())
@if($ssoButtons !== [])
    <div class="ag-stack ag-in" style="--i: 5" data-sso-buttons>
        <p class="ag-or">or</p>
        @foreach($ssoButtons as $sso)
            <a href="{{ route('admin.sso.redirect', $sso['id']) }}" class="ag-btn">{{ $sso['label'] }}</a>
        @endforeach
    </div>
@endif
