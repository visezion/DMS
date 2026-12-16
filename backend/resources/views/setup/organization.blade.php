@extends('setup.layout')
@section('content')
    <h2><span class="ico"><x-icon name="building-2" :size="18" /></span>1. Your organization</h2>
    <p>The name appears in the console and on the certificates DMS generates. The time zone is used for schedules and reports.</p>
    <form method="POST" action="{{ route('setup.organization.save') }}">
        @csrf
        <label for="name">Organization name</label>
        <input id="name" type="text" name="name" required maxlength="120" value="{{ old('name', app(\App\Services\Settings\SettingsService::class)->get('org.name')) }}">
        <label for="timezone">Time zone</label>
        <select id="timezone" name="timezone">
            @foreach ($timezones as $tz)
                <option value="{{ $tz }}" @selected(old('timezone', app(\App\Services\Settings\SettingsService::class)->get('org.timezone') ?? $guessTimezone) === $tz)>{{ $tz }}</option>
            @endforeach
        </select>
        <button type="submit">Next</button>
    </form>
@endsection
