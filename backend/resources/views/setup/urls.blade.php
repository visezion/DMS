@extends('setup.layout')
@section('content')
    <h2><span class="ico"><x-icon name="globe" :size="18" /></span>3. Server address</h2>
    <p>How will computers and browsers reach this server? One address per line, the first is the main one, for example <span class="mono">https://dms.example.org</span> or <span class="mono">https://10.0.0.5</span>. Add every name or IP that people or agents use: the server certificate is issued for exactly these.</p>
    <form method="POST" action="{{ route('setup.urls.save') }}">
        @csrf
        <label for="urls">Public address(es)</label>
        <textarea id="urls" name="urls" required spellcheck="false" placeholder="https://dms.example.org">{{ old('urls', implode("\n", $urls) ?: '') }}</textarea>
        <p>This page was opened as <span class="mono">{{ $suggested }}</span>. Use https:// addresses for anything beyond a quick test.</p>
        <button type="submit">Next</button>
    </form>
@endsection
