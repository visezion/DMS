@extends('setup.layout')
@section('content')
    <h2><span class="ico"><x-icon name="file-badge" :size="18" /></span>4. Certificates (encryption)</h2>
    <p>Connections stay encrypted whatever you choose. The question is who vouches for the server certificate. Nothing is bought or sent to a third party.</p>
    <form method="POST" action="{{ route('setup.pki.save') }}">
        @csrf
        @php $choice = old('choice', $pkiMode ?? 'internal'); @endphp
        <div class="choice">
            <label><input type="radio" name="choice" value="internal" @checked($choice === 'internal')> Generate an internal certificate authority (recommended)</label>
            <p>DMS creates a root and an issuing CA (ECDSA P-256) and a server certificate for your addresses, renews it automatically, and pins the root in agent installers. Browsers on PCs without the root installed will show a warning until you install it (Settings, Certificates & trust explains how).</p>
        </div>
        <div class="choice">
            <label><input type="radio" name="choice" value="imported" @checked($choice === 'imported')> Import my existing CA</label>
            <p>Paste the issuing CA certificate and its private key (PEM). The key is stored encrypted with this server's APP_KEY.</p>
            <label for="ca_cert">CA certificate (PEM)</label><textarea id="ca_cert" name="ca_cert" spellcheck="false">{{ old('ca_cert') }}</textarea>
            <label for="ca_key">CA private key (PEM)</label><textarea id="ca_key" name="ca_key" spellcheck="false" autocomplete="off"></textarea>
            <label for="ca_passphrase">Key passphrase (if any)</label><input id="ca_passphrase" type="password" name="ca_passphrase" autocomplete="off">
            <label for="ca_root">Root certificate (PEM, if the CA above is an intermediate)</label><textarea id="ca_root" name="ca_root" spellcheck="false">{{ old('ca_root') }}</textarea>
        </div>
        <div class="choice">
            <label><input type="radio" name="choice" value="acme" @checked($choice === 'acme')> Use a public/ACME certificate (Let's Encrypt, a corporate CA)</label>
            <p>Your reverse proxy (Caddy, nginx + certbot) obtains and renews the certificate; DMS creates no CA. Requires a public DNS name. Agents use the operating system trust store.</p>
        </div>
        <button type="submit">Next</button>
    </form>
@endsection
