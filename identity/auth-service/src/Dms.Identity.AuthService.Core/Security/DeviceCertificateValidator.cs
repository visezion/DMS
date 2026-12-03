using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using Dms.Identity.AuthService.Config;

namespace Dms.Identity.AuthService.Security;

/// <summary>Result of checking a device certificate. <see cref="DeviceId"/> is set only when <see cref="Accepted"/>.</summary>
public sealed record DeviceCertificateResult(bool Accepted, string? DeviceId, string Reason)
{
    public static DeviceCertificateResult Reject(string reason) => new(false, null, reason);
}

/// <summary>
/// Accepts only client certificates issued by the DMS issuing CA, still valid, clientAuth, and not on the revoked-serial list.
/// The device id is read the way DMS issues it (<c>PkiService::issueDeviceCertificate</c>): SAN URI <c>urn:dms:device:&lt;id&gt;</c>,
/// with the subject <c>CN=&lt;id&gt;</c> as the fallback.
/// </summary>
public sealed class DeviceCertificateValidator(ISettingsProvider settings, TimeProvider? time = null)
{
    private const string DeviceUriPrefix = "urn:dms:device:";
    private const string ClientAuthOid = "1.3.6.1.5.5.7.3.2";
    private static readonly System.Text.RegularExpressions.Regex DeviceIdShape = new("^[A-Za-z0-9._-]{1,64}$", System.Text.RegularExpressions.RegexOptions.Compiled);

    private readonly TimeProvider _time = time ?? TimeProvider.System;
    private readonly object _gate = new();
    private string? _cachedPem;
    private X509Certificate2Collection? _cachedCas;

    public DeviceCertificateResult Validate(X509Certificate2? cert)
    {
        if (cert is null)
        {
            return DeviceCertificateResult.Reject("no_client_certificate");
        }

        var current = settings.Current;
        if (string.IsNullOrWhiteSpace(current.IssuingCaPem))
        {
            return DeviceCertificateResult.Reject("no_issuing_ca_configured");
        }

        if (current.RevokedSerials.Contains(SettingsProvider.NormaliseSerial(cert.SerialNumber)))
        {
            return DeviceCertificateResult.Reject("certificate_revoked");
        }

        X509Certificate2Collection cas;
        try
        {
            cas = CasFor(current.IssuingCaPem);
        }
        catch (CryptographicException)
        {
            return DeviceCertificateResult.Reject("issuing_ca_unreadable");
        }

        if (cas.Count == 0)
        {
            return DeviceCertificateResult.Reject("issuing_ca_unreadable");
        }

        using var chain = new X509Chain();
        chain.ChainPolicy.RevocationMode = X509RevocationMode.NoCheck; // revocation is the serial list above
        chain.ChainPolicy.TrustMode = X509ChainTrustMode.CustomRootTrust;
        chain.ChainPolicy.CustomTrustStore.AddRange(cas);
        chain.ChainPolicy.ExtraStore.AddRange(cas);
        chain.ChainPolicy.ApplicationPolicy.Add(new Oid(ClientAuthOid));
        chain.ChainPolicy.VerificationTime = _time.GetUtcNow().UtcDateTime;
        if (!CertificateTrust.BuildAcceptingConfiguredAnchor(chain, cert, cas))
        {
            return DeviceCertificateResult.Reject("untrusted_certificate");
        }

        string? deviceId = DeviceIdOf(cert);
        return deviceId is null
            ? DeviceCertificateResult.Reject("no_device_id_in_certificate")
            : new DeviceCertificateResult(true, deviceId, "ok");
    }

    /// <summary>The DMS device id carried by the certificate, or <c>null</c> when it has none in the expected shape.</summary>
    public static string? DeviceIdOf(X509Certificate2 cert)
    {
        string? id = CertificateNames.Uris(cert)
            .Where(u => u.StartsWith(DeviceUriPrefix, StringComparison.Ordinal))
            .Select(u => u[DeviceUriPrefix.Length..])
            .FirstOrDefault() ?? CertificateNames.CommonName(cert);
        return id is not null && DeviceIdShape.IsMatch(id) ? id : null;
    }

    private X509Certificate2Collection CasFor(string pem)
    {
        lock (_gate)
        {
            if (_cachedCas is null || !string.Equals(_cachedPem, pem, StringComparison.Ordinal))
            {
                _cachedCas = CertificateTrust.LoadPem(pem);
                _cachedPem = pem;
            }

            return _cachedCas;
        }
    }
}
