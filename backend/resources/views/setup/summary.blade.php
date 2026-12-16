@extends('setup.layout')
@section('content')
    <h2><span class="ico"><x-icon name="circle-check" :size="18" /></span>5. Review and finish</h2>
    <p style="border:1px solid var(--line); border-radius:12px; padding:12px 14px; background:var(--soft)">Organization: <strong>{{ $summary['organization'] }}</strong> ({{ $summary['timezone'] }})<br>
        Administrator: <strong>{{ $summary['admin'] }}</strong> (MFA enabled)<br>
        Server address(es): <span class="mono">{{ implode(', ', $summary['urls']) }}</span><br>
        Certificates: <strong>{{ match ($summary['pki_mode']) { 'internal' => 'internal CA', 'imported' => 'imported CA', 'acme' => 'public/ACME (managed by your proxy)', default => '-' } }}</strong></p>
    @if ($summary['root_fingerprint'])
        <p class="note">Root CA SHA-256 fingerprint (compare before trusting it on any PC):<br><span class="mono">{{ implode(':', str_split(strtoupper($summary['root_fingerprint']), 2)) }}</span><br>
            <a href="{{ route('pki.root-ca') }}">Download the root certificate</a>.
            @if ($summary['server_cert'])With the Docker stack run <span class="mono">sudo dmsctl mode production</span> on the server (or sudo dms-setup, Configure Integrations, Server mode) to serve HTTPS only with this certificate; for another proxy use the files in the TLS deploy folder (fullchain.pem, privkey.pem), see deploy/README.md.@endif</p>
    @endif
    <p class="note" data-trust-root-line>Agent trust root:
        @if ($summary['trust_root'] === 'ready')<strong>exists</strong>. Agent installers carry it, so agents can verify commands.
        @elseif ($summary['trust_root'] === 'unreadable')<strong>its private key cannot be read</strong>. Restore the key folder and APP_KEY from a backup.
        @else<strong>will be created when you finish</strong>. Without it no agent can run a job.@endif</p>
    <p>Finishing closes this wizard permanently and signs you out. Then sign in with the administrator account and its authenticator app.</p>
    <p>After you sign in, <strong>Getting started</strong> (in the menu under Overview) shows the rest of the setup in order: backups, your directory, the agent, the first PC and more, and tells you when the system is ready for production.</p>
    <form method="POST" action="{{ route('setup.complete') }}">@csrf<button type="submit">Finish setup</button></form>
@endsection
