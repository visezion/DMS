@extends('setup.layout')
@section('content')
    <h2>5. Review and finish</h2>
    <p>Organization: <strong>{{ $summary['organization'] }}</strong> ({{ $summary['timezone'] }})<br>
        Administrator: <strong>{{ $summary['admin'] }}</strong> (MFA enabled)<br>
        Server address(es): <span class="mono">{{ implode(', ', $summary['urls']) }}</span><br>
        Certificates: <strong>{{ match ($summary['pki_mode']) { 'internal' => 'internal CA', 'imported' => 'imported CA', 'acme' => 'public/ACME (managed by your proxy)', default => '-' } }}</strong></p>
    @if ($summary['root_fingerprint'])
        <p class="note">Root CA SHA-256 fingerprint (compare before trusting it on any PC):<br><span class="mono">{{ implode(':', str_split(strtoupper($summary['root_fingerprint']), 2)) }}</span><br>
            <a href="{{ route('pki.root-ca') }}">Download the root certificate</a>.
            @if ($summary['server_cert'])With the Docker stack run <span class="mono">sudo dmsctl mode production</span> on the server (or sudo dms-setup, Configure Integrations, Server mode) to serve HTTPS only with this certificate; for another proxy use the files in the TLS deploy folder (fullchain.pem, privkey.pem), see deploy/README.md.@endif</p>
    @endif
    <p>Finishing closes this wizard permanently and signs you out. Then sign in with the administrator account and its authenticator app.</p>
    <form method="POST" action="{{ route('setup.complete') }}">@csrf<button type="submit">Finish setup</button></form>
@endsection
