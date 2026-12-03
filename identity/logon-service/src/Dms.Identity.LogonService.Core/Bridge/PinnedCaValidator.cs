using System.Net.Security;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;

namespace Dms.Identity.LogonService.Bridge;

/// <summary>
/// Server certificate check for the bridge: the chain must build to, and pass through, one of the pinned DMS CA certificates (the operating system
/// trust store is not consulted), and the host name must match (a name mismatch reported by the platform is never ignored).
/// Same rules as the agent's <c>PinnedCaValidator</c>; kept as a separate copy so this service has no dependency on the agent.
/// </summary>
public static class PinnedCaValidator
{
    public static X509Certificate2Collection ParsePins(string pem)
    {
        var pins = new X509Certificate2Collection();
        if (!string.IsNullOrWhiteSpace(pem))
        {
            // A bundle joined without a newline ("...END CERTIFICATE----------BEGIN CERTIFICATE...") would import as zero certificates.
            pins.ImportFromPem(pem.Replace("-----END CERTIFICATE----------BEGIN CERTIFICATE-----", "-----END CERTIFICATE-----\n-----BEGIN CERTIFICATE-----", StringComparison.Ordinal));
        }

        return pins;
    }

    public static bool Validate(X509Certificate2? serverCertificate, X509Chain? presentedChain, SslPolicyErrors errors, X509Certificate2Collection pinnedCas)
    {
        if (serverCertificate is null || pinnedCas.Count == 0)
        {
            return false;
        }

        if ((errors & (SslPolicyErrors.RemoteCertificateNameMismatch | SslPolicyErrors.RemoteCertificateNotAvailable)) != 0)
        {
            return false;
        }

        using var chain = new X509Chain();
        chain.ChainPolicy.TrustMode = X509ChainTrustMode.CustomRootTrust;
        chain.ChainPolicy.RevocationMode = X509RevocationMode.NoCheck; // an internal CA publishes no CRL/OCSP in v1
        // The leaf must be allowed to act as a TLS server (a certificate without any EKU stays acceptable): a client-auth-only certificate
        // from the same CA, for example a device certificate, must not pass as the bridge.
        chain.ChainPolicy.ApplicationPolicy.Add(new Oid("1.3.6.1.5.5.7.3.1"));
        foreach (X509Certificate2 ca in pinnedCas)
        {
            chain.ChainPolicy.CustomTrustStore.Add(ca);
        }

        if (presentedChain is not null)
        {
            foreach (X509ChainElement element in presentedChain.ChainElements)
            {
                if (element.Certificate.Thumbprint != serverCertificate.Thumbprint)
                {
                    chain.ChainPolicy.ExtraStore.Add(element.Certificate);
                }
            }
        }

        if (!chain.Build(serverCertificate))
        {
            return false;
        }

        foreach (X509ChainElement element in chain.ChainElements)
        {
            foreach (X509Certificate2 ca in pinnedCas)
            {
                if (string.Equals(ca.Thumbprint, element.Certificate.Thumbprint, StringComparison.OrdinalIgnoreCase))
                {
                    return true;
                }
            }
        }

        return false;
    }
}
