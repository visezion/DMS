using System.Net;
using System.Net.Http;
using System.Net.Security;
using System.Security.Authentication;
using System.Security.Cryptography.X509Certificates;

namespace Dms.Agent.Core.Transport;

/// <summary>
/// Builds the HTTP handler of the agent. With a pinned internal CA the server certificate must chain to that CA (and only that CA: a
/// certificate that a public or rogue authority issued for the same name is refused). Without a pin the operating system trust store is
/// used. When a client-certificate provider is given and it returns a certificate (server mtls optional/required, certificate issued and valid), that certificate is presented
/// in the handshake; the device is authenticated by its request signature in every case.
/// </summary>
public static class MtlsHttpClientFactory
{
    public static SocketsHttpHandler CreateHandler(IReadOnlyList<X509Certificate2> pinnedCaCertificates, Func<X509Certificate2?>? clientCertificate = null)
    {
        var handler = new SocketsHttpHandler
        {
            AutomaticDecompression = DecompressionMethods.GZip | DecompressionMethods.Deflate,
            ConnectTimeout = TimeSpan.FromSeconds(10),
            PooledConnectionLifetime = TimeSpan.FromMinutes(10),
            PooledConnectionIdleTimeout = TimeSpan.FromMinutes(2),
            UseCookies = false,
            AllowAutoRedirect = false, // a redirect would move the signed request to another origin
        };

        handler.SslOptions.EnabledSslProtocols = SslProtocols.Tls12 | SslProtocols.Tls13;
        if (pinnedCaCertificates.Count > 0)
        {
            X509Certificate2[] pins = [.. pinnedCaCertificates];
            handler.SslOptions.RemoteCertificateValidationCallback = (_, certificate, chain, errors) =>
                PinnedCaValidator.Validate(certificate as X509Certificate2, chain, errors, pins);
        }

        if (clientCertificate is not null)
        {
            // Selected per handshake, so a certificate that is issued or renewed later is used by new connections without rebuilding the client.
            handler.SslOptions.LocalCertificateSelectionCallback = (_, _, _, _, _) =>
            {
                try
                {
                    return clientCertificate();
                }
                catch (Exception ex) when (ex is System.Security.Cryptography.CryptographicException or IOException or InvalidOperationException)
                {
                    return null; // never fail the handshake because of the optional client certificate
                }
            };
        }

        return handler;
    }
}

/// <summary>The certificate check of a pinned internal CA (pure; unit-tested with in-memory certificates).</summary>
public static class PinnedCaValidator
{
    /// <param name="serverCertificate">The certificate the server presented.</param>
    /// <param name="presentedChain">The chain the platform built (its intermediates are reused).</param>
    /// <param name="errors">The platform verdict. Chain errors are expected (the CA is private) and ignored; a name mismatch is not.</param>
    /// <param name="pinnedCas">The pinned CA certificates (root and/or intermediate).</param>
    public static bool Validate(X509Certificate2? serverCertificate, X509Chain? presentedChain, SslPolicyErrors errors, IReadOnlyList<X509Certificate2> pinnedCas)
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
        chain.ChainPolicy.RevocationMode = X509RevocationMode.NoCheck; // an internal CA publishes no CRL/OCSP by default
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

        // The chain must end in (or pass through) a pinned certificate.
        return chain.ChainElements.Cast<X509ChainElement>().Any(element =>
            pinnedCas.Any(ca => string.Equals(ca.Thumbprint, element.Certificate.Thumbprint, StringComparison.OrdinalIgnoreCase)));
    }
}
