using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using Dms.Agent.Core.CodeSigning;
using Dms.Agent.Core.Protocol;
using Xunit;

namespace Dms.Agent.Tests.CodeSigning;

/// <summary>An in-memory store: the real machine stores are never touched.</summary>
internal sealed class FakeCodeSigningStore : ICodeSigningCertificateStore
{
    public Dictionary<string, X509Certificate2> Items { get; } = new(StringComparer.OrdinalIgnoreCase);

    public IReadOnlyList<string> InstalledThumbprints() => Items.Keys.OrderBy(k => k).ToArray();

    public void Install(X509Certificate2 certificate) => Items[certificate.Thumbprint] = new X509Certificate2(certificate.RawData);

    public bool Remove(string thumbprint) => Items.Remove(thumbprint);
}

public sealed class CodeSigningTrustTests
{
    private static readonly DateTimeOffset Now = DateTimeOffset.UtcNow;

    /// <summary>Builds a certificate; the defaults are exactly what the DMS server makes.</summary>
    private static X509Certificate2 Make(string subject = "CN=DMS Agent Code Signing (Test School)", bool ca = false, string eku = "1.3.6.1.5.5.7.3.3", X509KeyUsageFlags usage = X509KeyUsageFlags.DigitalSignature, int bits = 3072, HashAlgorithmName? hash = null, bool addEku = true, int validDays = 3650, bool addBasic = true)
    {
        using var rsa = RSA.Create(bits);
        var request = new CertificateRequest(subject, rsa, hash ?? HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
        if (addBasic)
        {
            request.CertificateExtensions.Add(new X509BasicConstraintsExtension(ca, false, 0, true));
        }

        request.CertificateExtensions.Add(new X509KeyUsageExtension(usage, true));
        if (addEku)
        {
            request.CertificateExtensions.Add(new X509EnhancedKeyUsageExtension([new Oid(eku)], false));
        }

        return request.CreateSelfSigned(Now.AddDays(-1), Now.AddDays(validDays));
    }

    private static CommandEnvelopeDto Envelope(string action, string thumbprint, byte[]? der)
    {
        var payload = new Dictionary<string, object?> { ["action"] = action, ["thumbprint"] = thumbprint };
        if (der is not null)
        {
            payload["certificate_der_base64"] = Convert.ToBase64String(der);
        }

        return new CommandEnvelopeDto { Type = "codesign_trust", Payload = payload };
    }

    [Fact]
    public void The_server_certificate_shape_is_accepted()
    {
        using X509Certificate2 cert = Make();
        string? problem = CodeSigningCertificateRules.Problem(cert.RawData, cert.Thumbprint, Now, out X509Certificate2? parsed);
        Assert.Null(problem);
        Assert.NotNull(parsed);
        parsed!.Dispose();
    }

    [Fact]
    public void A_certificate_authority_is_refused()
    {
        using X509Certificate2 cert = Make(ca: true);
        Assert.NotNull(CodeSigningCertificateRules.Problem(cert.RawData, cert.Thumbprint, Now, out _));
    }

    [Theory]
    [InlineData("1.3.6.1.5.5.7.3.1")] // server authentication
    [InlineData("1.3.6.1.5.5.7.3.2")] // client authentication
    [InlineData("2.5.29.37.0")] // any extended key usage
    public void Another_extended_key_usage_is_refused(string eku)
    {
        using X509Certificate2 cert = Make(eku: eku);
        Assert.NotNull(CodeSigningCertificateRules.Problem(cert.RawData, cert.Thumbprint, Now, out _));
    }

    [Fact]
    public void A_certificate_with_two_usages_or_none_is_refused()
    {
        using X509Certificate2 none = Make(addEku: false);
        Assert.NotNull(CodeSigningCertificateRules.Problem(none.RawData, none.Thumbprint, Now, out _));

        using var rsa = RSA.Create(3072);
        var request = new CertificateRequest("CN=DMS Agent Code Signing (X)", rsa, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
        request.CertificateExtensions.Add(new X509BasicConstraintsExtension(false, false, 0, true));
        request.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.DigitalSignature, true));
        request.CertificateExtensions.Add(new X509EnhancedKeyUsageExtension([new Oid("1.3.6.1.5.5.7.3.3"), new Oid("1.3.6.1.5.5.7.3.1")], false));
        using X509Certificate2 two = request.CreateSelfSigned(Now.AddDays(-1), Now.AddDays(30));
        Assert.NotNull(CodeSigningCertificateRules.Problem(two.RawData, two.Thumbprint, Now, out _));
    }

    [Fact]
    public void Certificate_signing_usage_missing_basic_constraints_other_subjects_weak_keys_and_expiry_are_refused()
    {
        using X509Certificate2 certSign = Make(usage: X509KeyUsageFlags.DigitalSignature | X509KeyUsageFlags.KeyCertSign);
        Assert.NotNull(CodeSigningCertificateRules.Problem(certSign.RawData, certSign.Thumbprint, Now, out _));

        using X509Certificate2 noBasic = Make(addBasic: false);
        Assert.NotNull(CodeSigningCertificateRules.Problem(noBasic.RawData, noBasic.Thumbprint, Now, out _));

        using X509Certificate2 other = Make(subject: "CN=Some Other Publisher");
        Assert.NotNull(CodeSigningCertificateRules.Problem(other.RawData, other.Thumbprint, Now, out _));

        using X509Certificate2 weak = Make(bits: 1024);
        Assert.NotNull(CodeSigningCertificateRules.Problem(weak.RawData, weak.Thumbprint, Now, out _));

        using X509Certificate2 fine = Make();
        Assert.NotNull(CodeSigningCertificateRules.Problem(fine.RawData, fine.Thumbprint, Now.AddYears(11), out _));
        Assert.NotNull(CodeSigningCertificateRules.Problem(fine.RawData, fine.Thumbprint, Now.AddYears(-1), out _));
    }

    [Theory]
    [InlineData("CN=DMS Agent Code Signing (Test School), O=Evil")]
    [InlineData("CN=DMS Agent Code Signing (Test School), OU=x")]
    [InlineData("CN=DMS Agent Code Signing Evil")]
    [InlineData("CN=DMS Agent Code Signing (Test)Evil")]
    [InlineData("CN=DMS Agent Code Signing (A)+O=B")]
    [InlineData("O=Evil, CN=DMS Agent Code Signing")]
    [InlineData("CN=DMS Agent Code Signing ()")]
    [InlineData("CN=\"DMS Agent Code Signing (a,b)\"")]
    [InlineData("CN=\"DMS Agent Code Signing (a=b)\"")]
    public void A_subject_that_is_not_exactly_one_dms_common_name_is_refused_to_install_and_to_remove(string subject)
    {
        using X509Certificate2 cert = Make(subject: subject);
        Assert.NotNull(CodeSigningCertificateRules.Problem(cert.RawData, cert.Thumbprint, Now, out _));
        Assert.False(CodeSigningCertificateRules.HasExactSubject(cert), "the store filter used by Remove and the report must not match it either");
    }

    [Theory]
    [InlineData("CN=DMS Agent Code Signing")]
    [InlineData("CN=DMS Agent Code Signing (Test School)")]
    [InlineData("CN=DMS Agent Code Signing (Okul & Lise-1.0 _ğüş)")]
    public void The_exact_subject_forms_the_server_makes_are_accepted(string subject)
    {
        using X509Certificate2 cert = Make(subject: subject);
        Assert.True(CodeSigningCertificateRules.HasExactSubject(cert));
        Assert.Null(CodeSigningCertificateRules.Problem(cert.RawData, cert.Thumbprint, Now, out X509Certificate2? parsed));
        parsed?.Dispose();
    }

    [Fact]
    public void A_certificate_whose_signature_does_not_verify_with_its_own_key_is_refused()
    {
        using X509Certificate2 good = Make();
        Assert.True(CodeSigningCertificateRules.IsSelfSigned(good));

        // Subject equals issuer, but the signature bytes are damaged (the last byte of the DER is the end of the signature).
        byte[] tampered = (byte[])good.RawData.Clone();
        tampered[^1] ^= 0xFF;
        using var broken = new X509Certificate2(tampered);
        Assert.Equal(broken.Subject, broken.Issuer);
        Assert.False(CodeSigningCertificateRules.IsSelfSigned(broken));
        Assert.NotNull(CodeSigningCertificateRules.Problem(tampered, CodeSigningCertificateRules.Thumbprint(tampered), Now, out _));

        // Same names, issued by another key: a certificate "issued" by someone else but with the self-signed look.
        using var issuerKey = RSA.Create(3072);
        using var subjectKey = RSA.Create(3072);
        var request = new CertificateRequest("CN=DMS Agent Code Signing (Test School)", subjectKey, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
        request.CertificateExtensions.Add(new X509BasicConstraintsExtension(false, false, 0, true));
        request.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.DigitalSignature, true));
        request.CertificateExtensions.Add(new X509EnhancedKeyUsageExtension([new Oid("1.3.6.1.5.5.7.3.3")], false));
        var issuer = new X500DistinguishedName("CN=DMS Agent Code Signing (Test School)");
        byte[] serial = [1, 2, 3, 4, 5, 6, 7, 8];
        byte[] der = request.Create(issuer, X509SignatureGenerator.CreateForRSA(issuerKey, RSASignaturePadding.Pkcs1), Now.AddDays(-1), Now.AddDays(30), serial).RawData;
        using var impostor = new X509Certificate2(der);
        Assert.Equal(impostor.Subject, impostor.Issuer);
        Assert.False(CodeSigningCertificateRules.IsSelfSigned(impostor));
        Assert.NotNull(CodeSigningCertificateRules.Problem(der, CodeSigningCertificateRules.Thumbprint(der), Now, out _));
    }

    [Fact]
    public void A_validity_longer_than_eleven_years_is_refused_and_ten_years_is_fine()
    {
        using X509Certificate2 ten = Make(validDays: 3650);
        Assert.Null(CodeSigningCertificateRules.Problem(ten.RawData, ten.Thumbprint, Now, out X509Certificate2? parsed));
        parsed?.Dispose();

        using X509Certificate2 forever = Make(validDays: 365 * 25);
        Assert.NotNull(CodeSigningCertificateRules.Problem(forever.RawData, forever.Thumbprint, Now, out _));
    }

    [Fact]
    public void A_certificate_with_another_thumbprint_than_named_is_refused_and_garbage_too()
    {
        using X509Certificate2 a = Make();
        using X509Certificate2 b = Make();
        Assert.NotNull(CodeSigningCertificateRules.Problem(a.RawData, b.Thumbprint, Now, out _));
        Assert.NotNull(CodeSigningCertificateRules.Problem(a.RawData, "1234", Now, out _));
        Assert.NotNull(CodeSigningCertificateRules.Problem([1, 2, 3], CodeSigningCertificateRules.Thumbprint([1, 2, 3]), Now, out _));
        Assert.NotNull(CodeSigningCertificateRules.Problem([], string.Empty, Now, out _));
    }

    [Fact]
    public async Task Install_trusts_the_named_certificate_and_remove_takes_it_away()
    {
        var store = new FakeCodeSigningStore();
        var handler = new CodeSigningTrustHandler(store, () => Now);
        using X509Certificate2 cert = Make();

        var installed = await handler.ExecuteAsync(Envelope("install", cert.Thumbprint, cert.RawData), CancellationToken.None);
        Assert.Equal("success", installed.Status);
        Assert.Contains(cert.Thumbprint, store.InstalledThumbprints());

        var removed = await handler.ExecuteAsync(Envelope("remove", cert.Thumbprint, null), CancellationToken.None);
        Assert.Equal("success", removed.Status);
        Assert.Empty(store.InstalledThumbprints());
    }

    [Fact]
    public async Task Install_refuses_bad_certificates_and_changes_nothing()
    {
        var store = new FakeCodeSigningStore();
        var handler = new CodeSigningTrustHandler(store, () => Now);
        using X509Certificate2 ca = Make(ca: true);
        using X509Certificate2 tls = Make(eku: "1.3.6.1.5.5.7.3.1");
        using X509Certificate2 good = Make();

        Assert.Equal("failed", (await handler.ExecuteAsync(Envelope("install", ca.Thumbprint, ca.RawData), CancellationToken.None)).Status);
        Assert.Equal("failed", (await handler.ExecuteAsync(Envelope("install", tls.Thumbprint, tls.RawData), CancellationToken.None)).Status);
        Assert.Equal("failed", (await handler.ExecuteAsync(Envelope("install", ca.Thumbprint, good.RawData), CancellationToken.None)).Status);
        Assert.Equal("failed", (await handler.ExecuteAsync(Envelope("install", good.Thumbprint, null), CancellationToken.None)).Status);
        Assert.Equal("failed", (await handler.ExecuteAsync(Envelope("explode", good.Thumbprint, good.RawData), CancellationToken.None)).Status);
        Assert.Empty(store.InstalledThumbprints());
    }

    [Fact]
    public async Task Remove_needs_a_real_thumbprint()
    {
        var store = new FakeCodeSigningStore();
        var handler = new CodeSigningTrustHandler(store, () => Now);
        Assert.Equal("failed", (await handler.ExecuteAsync(Envelope("remove", "*", null), CancellationToken.None)).Status);
    }

    [Fact]
    public void The_report_lists_trusted_thumbprints_and_has_no_signer_for_an_unsigned_file()
    {
        var store = new FakeCodeSigningStore();
        using X509Certificate2 cert = Make();
        store.Install(cert);
        string file = Path.GetTempFileName();
        try
        {
            var report = CodeSigningReport.Build(store, file);
            Assert.Equal(cert.Thumbprint, report["trusted"]!.AsArray()[0]!.GetValue<string>());
            Assert.Null(report["signed_by"]);
        }
        finally
        {
            File.Delete(file);
        }
    }
}
