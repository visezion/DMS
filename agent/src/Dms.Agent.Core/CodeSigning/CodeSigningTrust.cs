using System.Formats.Asn1;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text.Json.Nodes;
using System.Text.RegularExpressions;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.CodeSigning;

/// <summary>
/// Rules for the one kind of certificate this agent installs as a trust anchor: the DMS server's own code-signing certificate
/// (docs/strategy/SETUP_AND_PKI.md, "Agent code signing"). The agent never installs a certificate that is not exactly that:
/// a certificate authority, a TLS or client-authentication certificate or anything with other usages is refused, so the trust
/// that is added to the machine can only ever make DMS-signed programs verify.
/// </summary>
public static class CodeSigningCertificateRules
{
    public const string CodeSigningEku = "1.3.6.1.5.5.7.3.3";

    /// <summary>The subject prefix of the certificate the DMS server creates ("CN=DMS Agent Code Signing (name)").</summary>
    public const string SubjectPrefix = "CN=DMS Agent Code Signing";

    /// <summary>The only common names we accept: "DMS Agent Code Signing" or "DMS Agent Code Signing (name)" (the server cleans the name to these characters).</summary>
    private static readonly Regex CommonNamePattern = new(@"^DMS Agent Code Signing(?: \([\p{L}\p{N} ._&-]{1,64}\))?$", RegexOptions.CultureInvariant);

    /// <summary>Longest validity accepted (the server makes 10 years).</summary>
    public static readonly TimeSpan MaxValidity = TimeSpan.FromDays(11 * 366);

    /// <summary>Largest certificate accepted (bytes of DER): a real one is about 1.3 KB.</summary>
    public const int MaxDerLength = 8192;

    public static string Thumbprint(byte[] der) => Convert.ToHexString(SHA1.HashData(der));

    /// <summary>
    /// Checks a certificate the server named by thumbprint. Returns <c>null</c> when it may be installed, otherwise the reason.
    /// Everything is checked on the received bytes: the thumbprint the server named must be the SHA-1 of those bytes.
    /// </summary>
    public static string? Problem(byte[] der, string expectedThumbprint, DateTimeOffset now, out X509Certificate2? certificate)
    {
        certificate = null;
        if (der.Length == 0 || der.Length > MaxDerLength)
        {
            return "the certificate is empty or too large";
        }

        string wanted = NormalizeThumbprint(expectedThumbprint);
        if (wanted.Length != 40)
        {
            return "the thumbprint is not a SHA-1 thumbprint (40 hexadecimal characters)";
        }

        if (!string.Equals(Thumbprint(der), wanted, StringComparison.OrdinalIgnoreCase))
        {
            return "the certificate does not have the thumbprint the server named";
        }

        X509Certificate2 cert;
        try
        {
            cert = new X509Certificate2(der);
        }
        catch (CryptographicException)
        {
            return "the certificate cannot be read";
        }

        string? problem = ProblemOf(cert, now);
        if (problem is not null)
        {
            cert.Dispose();
            return problem;
        }

        certificate = cert;
        return null;
    }

    /// <summary>
    /// True when the subject is exactly ONE relative distinguished name, a single CN of the form "DMS Agent Code Signing" or
    /// "DMS Agent Code Signing (name)". A prefix match is not enough: "CN=DMS Agent Code Signing, O=x" or "CN=DMS Agent Code Signing Evil"
    /// are not ours. Used to recognise our certificates in the stores (report, remove) and to accept a certificate for install.
    /// </summary>
    public static bool HasExactSubject(X509Certificate2 cert)
    {
        try
        {
            int count = 0;
            foreach (X500RelativeDistinguishedName rdn in cert.SubjectName.EnumerateRelativeDistinguishedNames())
            {
                count++;
                if (count > 1 || rdn.HasMultipleElements || rdn.GetSingleElementType().Value != "2.5.4.3")
                {
                    return false;
                }

                string? value = rdn.GetSingleElementValue();
                if (value is null || !CommonNamePattern.IsMatch(value))
                {
                    return false;
                }
            }

            return count == 1;
        }
        catch (Exception ex) when (ex is CryptographicException or ArgumentException or AsnContentException)
        {
            return false;
        }
    }

    /// <summary>
    /// Verifies the certificate's own signature with its own public key (RSA PKCS#1 or ECDSA with SHA-256/384/512): a real self-signed
    /// certificate. Equal subject and issuer strings prove nothing on their own.
    /// </summary>
    public static bool IsSelfSigned(X509Certificate2 cert)
    {
        try
        {
            if (!cert.SubjectName.RawData.AsSpan().SequenceEqual(cert.IssuerName.RawData))
            {
                return false;
            }

            var reader = new AsnReader(cert.RawData, AsnEncodingRules.DER);
            AsnReader certificate = reader.ReadSequence();
            byte[] tbs = certificate.ReadEncodedValue().ToArray();
            AsnReader algorithm = certificate.ReadSequence();
            string oid = algorithm.ReadObjectIdentifier();
            byte[] signature = certificate.ReadBitString(out int unused);
            if (unused != 0)
            {
                return false;
            }

            (string hash, bool rsa) = oid switch
            {
                "1.2.840.113549.1.1.11" => ("SHA256", true),
                "1.2.840.113549.1.1.12" => ("SHA384", true),
                "1.2.840.113549.1.1.13" => ("SHA512", true),
                "1.2.840.10045.4.3.2" => ("SHA256", false),
                "1.2.840.10045.4.3.3" => ("SHA384", false),
                "1.2.840.10045.4.3.4" => ("SHA512", false),
                _ => (string.Empty, false),
            };
            if (hash.Length == 0)
            {
                return false;
            }

            var name = new HashAlgorithmName(hash);
            if (rsa)
            {
                using RSA? key = cert.GetRSAPublicKey();
                return key is not null && key.VerifyData(tbs, signature, name, RSASignaturePadding.Pkcs1);
            }

            using ECDsa? ec = cert.GetECDsaPublicKey();
            return ec is not null && ec.VerifyData(tbs, signature, name, DSASignatureFormat.Rfc3279DerSequence);
        }
        catch (Exception ex) when (ex is CryptographicException or AsnContentException or InvalidOperationException)
        {
            return false;
        }
    }

    /// <summary>The shape rules, applied to a parsed certificate (also used to recognise our own certificates in the stores).</summary>
    public static string? ProblemOf(X509Certificate2 cert, DateTimeOffset now)
    {
        if (!HasExactSubject(cert))
        {
            return "the subject is not exactly one DMS code-signing common name";
        }

        if (!string.Equals(cert.Subject, cert.Issuer, StringComparison.Ordinal) || !IsSelfSigned(cert))
        {
            return "the certificate is not self-signed (its signature does not verify with its own key)";
        }

        if (cert.NotAfter.ToUniversalTime() - cert.NotBefore.ToUniversalTime() > MaxValidity)
        {
            return "the certificate is valid for longer than 11 years";
        }

        X509BasicConstraintsExtension? basic = cert.Extensions.OfType<X509BasicConstraintsExtension>().FirstOrDefault();
        if (basic is null || basic.CertificateAuthority)
        {
            return "the certificate is a certificate authority or has no basic constraints (CA:false is required)";
        }

        X509EnhancedKeyUsageExtension[] ekus = cert.Extensions.OfType<X509EnhancedKeyUsageExtension>().ToArray();
        if (ekus.Length != 1 || ekus[0].EnhancedKeyUsages.Count != 1 || ekus[0].EnhancedKeyUsages[0].Value != CodeSigningEku)
        {
            return "the extended key usage must be code signing and nothing else";
        }

        X509KeyUsageExtension? usage = cert.Extensions.OfType<X509KeyUsageExtension>().FirstOrDefault();
        if (usage is null || usage.KeyUsages.HasFlag(X509KeyUsageFlags.KeyCertSign) || usage.KeyUsages.HasFlag(X509KeyUsageFlags.CrlSign) || !usage.KeyUsages.HasFlag(X509KeyUsageFlags.DigitalSignature))
        {
            return "the key usage must be digital signature without certificate signing";
        }

        if (!HasStrongKey(cert))
        {
            return "the public key is too weak (RSA 2048 bits or an ECDSA P-256 key at least is required)";
        }

        if (cert.SignatureAlgorithm.Value is "1.2.840.113549.1.1.5" or "1.2.840.113549.1.1.4" or "1.2.840.10040.4.3")
        {
            return "the certificate signature uses a weak hash (SHA-1 or MD5)";
        }

        if (now < cert.NotBefore.ToUniversalTime().AddDays(-1) || now > cert.NotAfter.ToUniversalTime())
        {
            return "the certificate is not valid now";
        }

        return null;
    }

    private static bool HasStrongKey(X509Certificate2 cert)
    {
        using RSA? rsa = cert.GetRSAPublicKey();
        if (rsa is not null)
        {
            return rsa.KeySize >= 2048;
        }

        using ECDsa? ecdsa = cert.GetECDsaPublicKey();
        return ecdsa is not null && ecdsa.KeySize >= 256;
    }

    public static string NormalizeThumbprint(string? value) => (value ?? string.Empty).Replace(" ", string.Empty).Replace(":", string.Empty).Trim().ToUpperInvariant();
}

/// <summary>Where the certificate goes. Production: the machine stores; tests substitute an in-memory fake (no store writes).</summary>
public interface ICodeSigningCertificateStore
{
    /// <summary>Thumbprints of the DMS code-signing certificates that are present in BOTH the trusted publisher and the root store.</summary>
    IReadOnlyList<string> InstalledThumbprints();

    /// <summary>Adds the certificate (public part) to the trusted publisher store and the root store.</summary>
    void Install(X509Certificate2 certificate);

    /// <summary>Removes the certificate with this thumbprint from both stores, only when it is a DMS code-signing certificate.</summary>
    bool Remove(string thumbprint);
}

/// <summary>The machine stores: <c>LocalMachine\TrustedPublisher</c> and <c>LocalMachine\Root</c> (a self-signed leaf only chains when it is its own root).</summary>
public sealed class WindowsCodeSigningCertificateStore : ICodeSigningCertificateStore
{
    private static readonly StoreName[] Stores = [StoreName.TrustedPublisher, StoreName.Root];

    public IReadOnlyList<string> InstalledThumbprints()
    {
        HashSet<string>? both = null;
        foreach (StoreName name in Stores)
        {
            var found = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            using var store = new X509Store(name, StoreLocation.LocalMachine);
            store.Open(OpenFlags.ReadOnly);
            foreach (X509Certificate2 c in store.Certificates)
            {
                using (c)
                {
                    if (CodeSigningCertificateRules.HasExactSubject(c))
                    {
                        found.Add(c.Thumbprint);
                    }
                }
            }

            both = both is null ? found : [.. both.Intersect(found, StringComparer.OrdinalIgnoreCase)];
        }

        return both?.OrderBy(t => t, StringComparer.OrdinalIgnoreCase).ToArray() ?? [];
    }

    public void Install(X509Certificate2 certificate)
    {
        // Public part only: re-create from the raw data so no private key association can ever travel with it.
        using var publicOnly = new X509Certificate2(certificate.RawData);
        foreach (StoreName name in Stores)
        {
            using var store = new X509Store(name, StoreLocation.LocalMachine);
            store.Open(OpenFlags.ReadWrite);
            store.Add(publicOnly);
        }
    }

    public bool Remove(string thumbprint)
    {
        bool removed = false;
        foreach (StoreName name in Stores)
        {
            using var store = new X509Store(name, StoreLocation.LocalMachine);
            store.Open(OpenFlags.ReadWrite);
            foreach (X509Certificate2 c in store.Certificates.Find(X509FindType.FindByThumbprint, thumbprint, validOnly: false))
            {
                using (c)
                {
                    // Never remove anything that is not shaped like our certificate (a thumbprint collision is not possible, but the rule is cheap).
                    if (CodeSigningCertificateRules.HasExactSubject(c))
                    {
                        store.Remove(c);
                        removed = true;
                    }
                }
            }
        }

        return removed;
    }
}

/// <summary>
/// Job <c>codesign_trust</c>: <c>action</c> = <c>install</c> (with <c>thumbprint</c> and <c>certificate_der_base64</c>) or <c>remove</c> (with <c>thumbprint</c>).
/// The command arrives in the signed command envelope (verified against the pinned trust root before any handler runs), which is what
/// authenticates the certificate. Nothing is fetched from anywhere else.
/// </summary>
public sealed class CodeSigningTrustHandler : Jobs.IJobHandler
{
    private readonly ICodeSigningCertificateStore _store;
    private readonly Func<DateTimeOffset> _clock;

    public CodeSigningTrustHandler()
        : this(new WindowsCodeSigningCertificateStore(), () => DateTimeOffset.UtcNow)
    {
    }

    public CodeSigningTrustHandler(ICodeSigningCertificateStore store, Func<DateTimeOffset> clock)
    {
        _store = store;
        _clock = clock;
    }

    public string JobType => "codesign_trust";

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string action = Read(envelope.Payload, "action").ToLowerInvariant();
        string thumbprint = CodeSigningCertificateRules.NormalizeThumbprint(Read(envelope.Payload, "thumbprint"));
        try
        {
            if (action == "install")
            {
                byte[] der;
                try
                {
                    der = Convert.FromBase64String(Read(envelope.Payload, "certificate_der_base64"));
                }
                catch (FormatException)
                {
                    return Task.FromResult<(string, int, object?)>(Failed("the certificate is not valid base64"));
                }

                string? problem = CodeSigningCertificateRules.Problem(der, thumbprint, _clock(), out X509Certificate2? cert);
                if (problem is not null || cert is null)
                {
                    return Task.FromResult<(string, int, object?)>(Failed("refused: " + problem));
                }

                using (cert)
                {
                    _store.Install(cert);
                }

                return Task.FromResult<(string, int, object?)>(("success", 0, new { message = "the DMS code-signing certificate is trusted", thumbprint, installed = _store.InstalledThumbprints() }));
            }

            if (action == "remove")
            {
                if (CodeSigningCertificateRules.NormalizeThumbprint(thumbprint).Length != 40)
                {
                    return Task.FromResult<(string, int, object?)>(Failed("the thumbprint is not a SHA-1 thumbprint"));
                }

                bool removed = _store.Remove(thumbprint);
                return Task.FromResult<(string, int, object?)>(("success", 0, new { message = removed ? "the DMS code-signing certificate was removed" : "the certificate was not present", thumbprint, installed = _store.InstalledThumbprints() }));
            }
        }
        catch (Exception ex) when (ex is CryptographicException or UnauthorizedAccessException or IOException)
        {
            return Task.FromResult<(string, int, object?)>(Failed("the certificate store refused the change: " + ex.GetType().Name));
        }

        return Task.FromResult<(string, int, object?)>(Failed("unknown action (install or remove)"));
    }

    private static (string, int, object?) Failed(string message) => ("failed", 1, new { error = message });

    private static string Read(Dictionary<string, object?> payload, string key) => payload.TryGetValue(key, out object? value) ? value?.ToString() ?? string.Empty : string.Empty;
}

/// <summary>What the check-in reports about code signing: which DMS certificates this PC trusts and who signed the running agent.</summary>
public static class CodeSigningReport
{
    private static readonly object Gate = new();
    private static DateTimeOffset _at = DateTimeOffset.MinValue;
    private static JsonObject? _cached;

    /// <summary>Cached for 10 minutes: reading two machine stores on every check-in is wasteful.</summary>
    public static JsonObject Current(ICodeSigningCertificateStore? store = null, string? ownFile = null)
    {
        lock (Gate)
        {
            if (_cached is not null && DateTimeOffset.UtcNow - _at < TimeSpan.FromMinutes(10))
            {
                return (JsonObject)_cached.DeepClone();
            }

            _cached = Build(store ?? new WindowsCodeSigningCertificateStore(), ownFile ?? Environment.ProcessPath);
            _at = DateTimeOffset.UtcNow;
            return (JsonObject)_cached.DeepClone();
        }
    }

    public static JsonObject Build(ICodeSigningCertificateStore store, string? ownFile)
    {
        var trusted = new JsonArray();
        try
        {
            foreach (string t in store.InstalledThumbprints())
            {
                trusted.Add(t);
            }
        }
        catch (Exception ex) when (ex is CryptographicException or UnauthorizedAccessException or IOException)
        {
            // Not readable: reported as empty.
        }

        return new JsonObject { ["trusted"] = trusted, ["signed_by"] = SignedBy(ownFile) };
    }

    /// <summary>SHA-1 thumbprint of the certificate that signed the file, or <c>null</c> when it is unsigned. Does not judge validity.</summary>
    public static string? SignedBy(string? path)
    {
        if (string.IsNullOrEmpty(path) || !File.Exists(path))
        {
            return null;
        }

        try
        {
#pragma warning disable SYSLIB0057 // CreateFromSignedFile is the only API that reads the Authenticode signer; the value is only reported.
            using var cert = new X509Certificate2(X509Certificate.CreateFromSignedFile(path));
#pragma warning restore SYSLIB0057
            return cert.Thumbprint;
        }
        catch (Exception ex) when (ex is CryptographicException or IOException or UnauthorizedAccessException or PlatformNotSupportedException)
        {
            return null;
        }
    }
}
