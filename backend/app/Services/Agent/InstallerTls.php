<?php

namespace App\Services\Agent;

use App\Services\Pki\PkiService;
use App\Services\Pki\SanList;
use App\Services\Trust\TrustRootService;

/**
 * HTTPS for the agent install commands on a fresh PC.
 *
 * The commands download with Windows PowerShell 5.1 (Invoke-WebRequest), which checks the server certificate against the Windows
 * trust store. A DMS server with its own internal CA is not in that store on a new PC, so the very first download failed
 * ("Could not establish trust relationship") although the agent itself pins the DMS root. The preamble makes the commands check
 * the server like the agent does (Dms.Agent.Core PinnedCaValidator): the certificate must match the address and chain to the
 * pinned DMS root, which travels inside the command. Nothing is added to the Windows trust store, and no certificate check is
 * switched off. It also enables TLS 1.2, which older .NET Framework defaults leave off.
 */
class InstallerTls
{
    public function __construct(
        private readonly TrustRootService $trust,
        private readonly PkiService $pki,
    ) {}

    /** One line of PowerShell for the start of a command or script (no double quotes and no %, so it is safe in cmd and in a -Command argument). */
    public function preamble(): string
    {
        $root = $this->trust->caCertificatePem();
        $intermediates = [];
        try {
            $issuing = $this->pki->issuingCa()?->certificate_pem;
            if (is_string($issuing) && $root !== null && self::derBase64($issuing) !== self::derBase64($root)) {
                $intermediates[] = $issuing;
            }
        } catch (\Throwable) {
            // no PKI tables yet
        }

        return self::preambleFor($root, $intermediates);
    }

    /**
     * @param  list<string>  $intermediatesPem  the issuing CA(s). Windows PowerShell hands the check only the server's own certificate
     *                                          (the intermediates the server sends are not in it), so the issuing CA travels too.
     *                                          After rotate-issuing, install commands must be generated again.
     */
    public static function preambleFor(?string $rootPem, array $intermediatesPem = []): string
    {
        $tls = '[Net.ServicePointManager]::SecurityProtocol=[Net.ServicePointManager]::SecurityProtocol -bor 3072;';
        $der = $rootPem !== null ? self::derBase64($rootPem) : null;
        if ($der === null) {
            return $tls; // no internal CA (public certificate / ACME): the Windows trust store is the right check
        }
        $extra = array_values(array_filter(array_map(fn (string $pem) => self::derBase64($pem), $intermediatesPem)));
        // @(,x) keeps a single byte[] as one element (@(x) would unroll it into bytes).
        $extraPs = $extra === [] ? '' : ',@('.(count($extra) === 1 ? ',' : '').implode(',', array_map(fn (string $b) => "[Convert]::FromBase64String('".$b."')", $extra)).')';

        // The check is C# (Add-Type): Windows PowerShell 5.1 calls the validation callback on a network thread where a PowerShell
        // script block cannot run ("There is no Runspace available"). Where Add-Type is blocked (Constrained Language Mode), the
        // command carries on with the Windows trust store, as before.
        $csharp = (string) preg_replace('/\s*\n\s*/', ' ', trim(self::CHECK_CSHARP));

        return $tls
            ."try{if(-not ('DmsPinnedTls' -as [type])){Add-Type -TypeDefinition '".$csharp."'};"
            ."[DmsPinnedTls]::Use([Convert]::FromBase64String('".$der."')".($extraPs !== '' ? $extraPs : ',$null').")}catch{};";
    }

    /** Same rule as Dms.Agent.Core PinnedCaValidator. No single or double quotes, no % and no ! (it goes inside cmd and PowerShell quoting). */
    private const CHECK_CSHARP = <<<'CS'
        using System; using System.Net; using System.Net.Security; using System.Security.Cryptography.X509Certificates;
        public static class DmsPinnedTls {
            public static X509Certificate2 Root;
            public static X509Certificate2Collection Intermediates = new X509Certificate2Collection();
            public static bool Check(object sender, X509Certificate presented, X509Chain chain, SslPolicyErrors errors) {
                if (presented == null || Root == null) { return false; }
                if ((errors & (SslPolicyErrors.RemoteCertificateNameMismatch | SslPolicyErrors.RemoteCertificateNotAvailable)) > SslPolicyErrors.None) { return false; }
                X509Chain built = new X509Chain();
                built.ChainPolicy.RevocationMode = X509RevocationMode.NoCheck;
                built.ChainPolicy.VerificationFlags = X509VerificationFlags.AllowUnknownCertificateAuthority;
                built.ChainPolicy.ExtraStore.Add(Root);
                built.ChainPolicy.ExtraStore.AddRange(Intermediates);
                if (chain is X509Chain) { foreach (X509ChainElement element in chain.ChainElements) { built.ChainPolicy.ExtraStore.Add(element.Certificate); } }
                if (built.Build(new X509Certificate2(presented)) == false) { return false; }
                return built.ChainElements[built.ChainElements.Count - 1].Certificate.Thumbprint == Root.Thumbprint;
            }
            public static void Use(byte[] der, object[] intermediates) {
                Root = new X509Certificate2(der);
                if (intermediates is object[]) { foreach (object item in intermediates) { Intermediates.Add(new X509Certificate2((byte[])item)); } }
                ServicePointManager.ServerCertificateValidationCallback = Check;
            }
        }
        CS;

    /**
     * The address PCs will use is not in the server certificate: the agent refuses a certificate for another name, so it would
     * install and never connect. Null when the address is covered, is plain HTTP, or there is no internal server certificate.
     *
     * @return array{host:string,covered:list<string>}|null
     */
    public function coverageProblem(string $url): ?array
    {
        if (! str_starts_with(strtolower($url), 'https://')) {
            return null;
        }
        try {
            $server = $this->pki->serverCertificate();
        } catch (\Throwable) {
            return null;
        }
        if ($server === null) {
            return null;
        }
        // parse_url, not SanList::hostOfUrl: that one only accepts a server root and throws on the /api/v1 path.
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $sans = array_values(array_filter(array_map(fn ($s) => is_array($s) ? (string) ($s['value'] ?? '') : (string) $s, (array) $server->sans)));
        if ($host === '' || self::covers($sans, $host)) {
            return null;
        }

        return ['host' => strtolower(trim($host, '[]')), 'covered' => $sans];
    }

    /** @param  list<string>  $sans */
    public static function covers(array $sans, string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        foreach ($sans as $san) {
            $san = strtolower(trim($san));
            if ($san === $host) {
                return true;
            }
            // A wildcard covers exactly one label and never an IP address.
            if (str_starts_with($san, '*.') && filter_var($host, FILTER_VALIDATE_IP) === false) {
                $dot = strpos($host, '.');
                if ($dot !== false && substr($host, $dot + 1) === substr($san, 2)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function derBase64(string $pem): ?string
    {
        if (! preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $m)) {
            return null;
        }
        $b64 = preg_replace('/\s+/', '', $m[1]);
        $der = base64_decode((string) $b64, true);

        return $der === false || $der === '' ? null : base64_encode($der);
    }
}
