using System.Net;
using System.Security.Cryptography.X509Certificates;

namespace Dms.Identity.AuthService.Security;

/// <summary>Chain and host-name checks for the server certificates of LDAPS (and any other TLS peer verified against a custom CA PEM).</summary>
public static class CertificateTrust
{
    /// <summary>
    /// Verifies a server certificate: chain to the given CA PEM (or the operating system store when none is given), validity dates,
    /// and that one of <paramref name="hosts"/> matches the certificate's names. Revocation is not checked (internal CAs have no
    /// reachable CRL in this design).
    /// </summary>
    public static bool VerifyServer(X509Certificate2 cert, IReadOnlyList<string> hosts, string? caPem, X509Certificate2Collection? intermediates = null)
    {
        if (!HostMatches(cert, hosts))
        {
            return false;
        }

        using var chain = new X509Chain();
        chain.ChainPolicy.RevocationMode = X509RevocationMode.NoCheck;
        chain.ChainPolicy.ApplicationPolicy.Add(new System.Security.Cryptography.Oid("1.3.6.1.5.5.7.3.1")); // serverAuth
        if (intermediates is not null)
        {
            chain.ChainPolicy.ExtraStore.AddRange(intermediates);
        }

        if (!string.IsNullOrWhiteSpace(caPem))
        {
            var cas = LoadPem(caPem);
            chain.ChainPolicy.TrustMode = X509ChainTrustMode.CustomRootTrust;
            chain.ChainPolicy.CustomTrustStore.AddRange(cas);
            chain.ChainPolicy.ExtraStore.AddRange(cas);
            return BuildAcceptingConfiguredAnchor(chain, cert, cas);
        }

        return chain.Build(cert);
    }

    /// <summary>
    /// Builds the chain with the configured CA certificates as the only trust anchors. An issuing CA (not a self-signed root)
    /// is a legitimate anchor here, which some platforms report as "partial chain"; that status is accepted only when the chain
    /// really contains one of the configured CA certificates, and any other problem still fails.
    /// </summary>
    public static bool BuildAcceptingConfiguredAnchor(X509Chain chain, X509Certificate2 cert, X509Certificate2Collection configuredCas)
    {
        if (chain.Build(cert))
        {
            return true;
        }

        var thumbprints = configuredCas.Select(c => c.Thumbprint).ToHashSet(StringComparer.OrdinalIgnoreCase);
        bool anchored = chain.ChainElements.Skip(1).Any(e => thumbprints.Contains(e.Certificate.Thumbprint));
        bool onlyAnchorStatuses = chain.ChainStatus.All(s => s.Status is X509ChainStatusFlags.PartialChain or X509ChainStatusFlags.UntrustedRoot);
        return anchored && onlyAnchorStatuses;
    }

    public static X509Certificate2Collection LoadPem(string pem)
    {
        var collection = new X509Certificate2Collection();
        collection.ImportFromPem(pem);
        return collection;
    }

    /// <summary>RFC 6125 style match: DNS names from the SAN (one wildcard label allowed), IP addresses, and the common name only when the certificate has no SAN.</summary>
    public static bool HostMatches(X509Certificate2 cert, IReadOnlyList<string> hosts)
    {
        foreach (string host in hosts)
        {
            if (IPAddress.TryParse(host, out var ip))
            {
                if (CertificateNames.IpAddresses(cert).Any(a => a.Equals(ip)))
                {
                    return true;
                }

                continue;
            }

            var dns = CertificateNames.DnsNames(cert);
            if (dns.Any(name => NameMatches(name, host)))
            {
                return true;
            }

            if (!CertificateNames.HasSubjectAltName(cert) && CertificateNames.CommonName(cert) is { } cn && NameMatches(cn, host))
            {
                return true;
            }
        }

        return false;
    }

    private static bool NameMatches(string pattern, string host)
    {
        if (pattern.StartsWith("*.", StringComparison.Ordinal))
        {
            int dot = host.IndexOf('.');
            return dot > 0 && string.Equals(pattern[1..], host[dot..], StringComparison.OrdinalIgnoreCase);
        }

        return string.Equals(pattern, host, StringComparison.OrdinalIgnoreCase);
    }
}
