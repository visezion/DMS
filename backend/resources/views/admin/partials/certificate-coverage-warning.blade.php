{{-- The address in the install command is not in the server certificate (InstallerTls::coverageProblem): the agent would refuse it. --}}
@if(!empty($problem['host']))
    <div class="rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800 space-y-1" role="alert" data-certificate-warning>
        <p class="font-semibold">The server certificate does not cover this address:</p>
        <p><span translate="no" class="font-mono">{{ $problem['host'] }}</span></p>
        <p>Certificate covers:</p>
        <p><span translate="no" class="font-mono">{{ implode(', ', $problem['covered'] ?? []) }}</span></p>
        <p>The agent refuses a certificate for another address: PCs would install it and never connect.</p>
        <p>Fix: Settings > Certificates and trust, issue the server certificate again with this address added, run dmsctl reload-proxy on the server, then generate the command again.</p>
    </div>
@endif
