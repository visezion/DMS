using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Security.Principal;

namespace Dms.Agent.Core.Pki;

/// <summary>
/// Production store: an EC P-256 CNG key in the Microsoft Software Key Storage Provider with <b>machine scope</b> (the agent runs as SYSTEM, which has
/// no usable CurrentUser store), export policy <c>None</c> (non-exportable) and a SYSTEM-only DACL, plus the issued certificate in
/// <c>LocalMachine\My</c>. The CA chain returned by the server is not installed anywhere: no CA is added to any trust store (the agent's pinned CA
/// is separate and unchanged). Not unit-testable without writing to the real store: <see cref="DeviceCertificateManager"/> is tested
/// with a fake of <see cref="IDeviceCertificateStore"/>, the pure parts through <see cref="DeviceCsr"/>.
/// </summary>
public sealed class WindowsDeviceCertificateStore : IDeviceCertificateStore
{
    public const string KeyNamePrefix = "DMS-mTLS-";
    private static readonly CngProvider Provider = CngProvider.MicrosoftSoftwareKeyStorageProvider;

    public PendingKey CreateKeyAndCsr(string deviceId)
    {
        string keyName = $"{KeyNamePrefix}{deviceId}-{DateTime.UtcNow:yyyyMMddHHmmssfff}";
        CngKey key = CreateKey(keyName, withSystemOnlyAcl: true);
        try
        {
            using var ecdsa = new ECDsaCng(key);
            return new PendingKey(keyName, DeviceCsr.Build(ecdsa, deviceId));
        }
        catch
        {
            key.Delete();
            throw;
        }
    }

    public X509Certificate2 Install(PendingKey pending, string certificatePem, string? chainPem, string deviceId)
    {
        using var certificate = X509Certificate2.CreateFromPem(certificatePem);
        using CngKey key = CngKey.Open(pending.KeyName, Provider, CngKeyOpenOptions.MachineKey);
        using var ecdsa = new ECDsaCng(key);
        DeviceCsr.VerifyIssued(certificate, ecdsa, deviceId, DateTimeOffset.UtcNow);

        using X509Certificate2 withKey = certificate.CopyWithPrivateKey(ecdsa);
        using var store = new X509Store(StoreName.My, StoreLocation.LocalMachine);
        store.Open(OpenFlags.ReadWrite);
        store.Add(withKey);
        return FindByThumbprint(store, certificate.Thumbprint) ?? throw new CryptographicException("the certificate was stored but cannot be read back with its key");
    }

    public void DiscardKey(string keyName)
    {
        if (!keyName.StartsWith(KeyNamePrefix, StringComparison.Ordinal) || !CngKey.Exists(keyName, Provider, CngKeyOpenOptions.MachineKey))
        {
            return;
        }

        using CngKey key = CngKey.Open(keyName, Provider, CngKeyOpenOptions.MachineKey);
        key.Delete();
    }

    public X509Certificate2? FindCurrent(string deviceId)
    {
        using var store = new X509Store(StoreName.My, StoreLocation.LocalMachine);
        store.Open(OpenFlags.ReadOnly);
        X509Certificate2? best = null;
        foreach (X509Certificate2 candidate in store.Certificates.Find(X509FindType.FindBySubjectDistinguishedName, DeviceCsr.SubjectFor(deviceId), validOnly: false))
        {
            if (candidate.HasPrivateKey && (best is null || candidate.NotBefore > best.NotBefore))
            {
                best?.Dispose();
                best = candidate;
            }
            else
            {
                candidate.Dispose();
            }
        }

        return best;
    }

    public void RemoveSuperseded(string deviceId, string keepThumbprint)
    {
        using var store = new X509Store(StoreName.My, StoreLocation.LocalMachine);
        store.Open(OpenFlags.ReadWrite);
        foreach (X509Certificate2 old in store.Certificates.Find(X509FindType.FindBySubjectDistinguishedName, DeviceCsr.SubjectFor(deviceId), validOnly: false))
        {
            using (old)
            {
                if (string.Equals(old.Thumbprint, keepThumbprint, StringComparison.OrdinalIgnoreCase))
                {
                    continue;
                }

                try
                {
                    if (old.GetECDsaPrivateKey() is ECDsaCng { Key.KeyName: { } name } && name.StartsWith(KeyNamePrefix, StringComparison.Ordinal))
                    {
                        store.Remove(old);
                        DiscardKey(name);
                        continue;
                    }
                }
                catch (CryptographicException)
                {
                    // Key already gone: still remove the certificate below.
                }

                store.Remove(old);
            }
        }
    }

    private static X509Certificate2? FindByThumbprint(X509Store store, string thumbprint)
    {
        X509Certificate2Collection found = store.Certificates.Find(X509FindType.FindByThumbprint, thumbprint, validOnly: false);
        return found.Count > 0 ? found[0] : null;
    }

    private static CngKey CreateKey(string name, bool withSystemOnlyAcl)
    {
        var parameters = new CngKeyCreationParameters
        {
            Provider = Provider,
            ExportPolicy = CngExportPolicies.None,
            KeyUsage = CngKeyUsages.Signing,
            KeyCreationOptions = CngKeyCreationOptions.MachineKey,
        };

        if (withSystemOnlyAcl)
        {
            // "Security Descr" with DACL_SECURITY_INFORMATION (4): only SYSTEM may use the key (the default would add Administrators).
            var descriptor = new RawSecurityDescriptor(ControlFlags.DiscretionaryAclPresent | ControlFlags.SelfRelative, null, null, null,
                new RawAcl(GenericAcl.AclRevision, 1));
            ((RawAcl)descriptor.DiscretionaryAcl!).InsertAce(0, new CommonAce(AceFlags.None, AceQualifier.AccessAllowed, 0x10000000 /* GENERIC_ALL */,
                new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null), false, null));
            byte[] binary = new byte[descriptor.BinaryLength];
            descriptor.GetBinaryForm(binary, 0);
            parameters.Parameters.Add(new CngProperty("Security Descr", binary, CngPropertyOptions.Persist | (CngPropertyOptions)4));
        }

        try
        {
            return CngKey.Create(CngAlgorithm.ECDsaP256, name, parameters);
        }
        catch (CryptographicException) when (withSystemOnlyAcl)
        {
            // The provider refused the descriptor: fall back to the default machine-key ACL (SYSTEM and Administrators) rather than no certificate.
            return CreateKey(name, withSystemOnlyAcl: false);
        }
    }
}
