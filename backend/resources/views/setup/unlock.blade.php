@extends('setup.layout')
@section('content')
    <h2><span class="ico"><x-icon name="lock-keyhole" :size="18" /></span>Enter the setup token</h2>
    <p>On the server run <span class="mono">php artisan dms:setup --web</span> (with Docker: <span class="mono">dmsctl setup-token</span>). It prints a one-time token that is valid for {{ config('dms.setup.token_ttl_minutes') }} minutes. Nobody can use this page without it.</p>
    <form method="POST" action="{{ route('setup.unlock') }}" autocomplete="off">
        @csrf
        <label for="token">Setup token</label>
        <input id="token" type="text" name="token" required autofocus spellcheck="false" placeholder="dms-xxxxxx-xxxxxx-xxxxxx-xxxxxx">
        <button type="submit">Continue</button>
    </form>
@endsection
