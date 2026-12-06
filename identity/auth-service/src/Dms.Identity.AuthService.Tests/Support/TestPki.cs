using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;

namespace Dms.Identity.AuthService.Tests.Support;

/// <summary>Builds throw-away certificates the way DMS issues them: root, issuing CA, and device certificates with CN=&lt;id&gt; and SAN URI urn:dms:device:&lt;id&gt;.</summary>
public sealed class TestPki : IDisposable
{
    public X509Certificate2 Root { get; }
    public X509Certificate2 Issuing { get; }
    private readonly RSA _issuingKey;
    private int _serial = 0x1000;

    public TestPki(string name = "Test")
    {
        using var rootKey = RSA.Create(2048);
        var rootReq = new CertificateRequest($"CN={name} Root", rootKey, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
        rootReq.CertificateExtensions.Add(new X509BasicConstraintsExtension(true, false, 0, true));
        rootReq.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.KeyCertSign | X509KeyUsageFlags.CrlSign, true));
        using var rootPublic = rootReq.CreateSelfSigned(DateTimeOffset.UtcNow.AddDays(-30), DateTimeOffset.UtcNow.AddYears(5));
        Root = new X509Certificate2(rootPublic.Export(X509ContentType.Cert));

        _issuingKey = RSA.Create(2048);
        var issuingReq = new CertificateRequest($"CN={name} Issuing CA", _issuingKey, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
        issuingReq.CertificateExtensions.Add(new X509BasicConstraintsExtension(true, false, 0, true));
        issuingReq.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.KeyCertSign | X509KeyUsageFlags.CrlSign, true));
        Issuing = issuingReq.Create(rootPublic, DateTimeOffset.UtcNow.AddDays(-20), DateTimeOffset.UtcNow.AddYears(3), new byte[] { 0x0A, 0x01 });
    }

    /// <summary>The PEM of the issuing CA only (an intermediate used as the trust anchor, as DMS configures it).</summary>
    public string IssuingPem => Issuing.ExportCertificatePem();

    public X509Certificate2 IssuingWithKey => Issuing.CopyWithPrivateKey(_issuingKey);

    public string ChainPem => string.Join(Environment.NewLine, Issuing.ExportCertificatePem(), Root.ExportCertificatePem()) + Environment.NewLine;

    public X509Certificate2 IssueDevice(string deviceId, bool withUri = true, DateTimeOffset? notAfter = null, bool clientAuth = true, string? cn = null)
    {
        using var key = RSA.Create(2048);
        var req = new CertificateRequest($"CN={cn ?? deviceId}", key, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
        req.CertificateExtensions.Add(new X509BasicConstraintsExtension(false, false, 0, true));
        req.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.DigitalSignature, true));
        // clientAuth by default; the other value gives a server-only certificate to prove the usage is enforced.
        req.CertificateExtensions.Add(new X509EnhancedKeyUsageExtension(new OidCollection { new(clientAuth ? "1.3.6.1.5.5.7.3.2" : "1.3.6.1.5.5.7.3.1") }, true));

        if (withUri)
        {
            var san = new SubjectAlternativeNameBuilder();
            san.AddUri(new Uri("urn:dms:device:" + deviceId));
            req.CertificateExtensions.Add(san.Build());
        }

        byte[] serial = BitConverter.GetBytes(Interlocked.Increment(ref _serial)).Reverse().ToArray();
        using var cert = req.Create(Issuing.CopyWithPrivateKey(_issuingKey), DateTimeOffset.UtcNow.AddDays(-1), notAfter ?? DateTimeOffset.UtcNow.AddDays(30), serial);
        return new X509Certificate2(cert.Export(X509ContentType.Cert));
    }

    public void Dispose()
    {
        _issuingKey.Dispose();
        Root.Dispose();
        Issuing.Dispose();
    }
}
