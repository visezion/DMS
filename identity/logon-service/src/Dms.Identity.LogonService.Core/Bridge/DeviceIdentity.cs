using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using Dms.Identity.LogonService.Config;

namespace Dms.Identity.LogonService.Bridge;

/// <summary>The device's DMS PKI certificate (client certificate for mutual TLS) and its device id.</summary>
public sealed record DeviceIdentity(X509Certificate2 Certificate, string DeviceId);

public interface IDeviceIdentityProvider
{
    /// <summary>Returns the current device identity, or null when the device has no usable certificate yet.</summary>
    DeviceIdentity? Get();
}

/// <summary>
/// Reads, never writes, the certificate the DMS agent installs (<c>WindowsDeviceCertificateStore</c> in <c>agent/src/Dms.Agent.Core/Pki</c>):
/// <c>LocalMachine\My</c>, subject exactly <c>CN=&lt;deviceId&gt;</c>, machine-scope CNG key named <c>DMS-mTLS-&lt;deviceId&gt;-&lt;timestamp&gt;</c>.
/// The newest currently valid certificate with such a key wins. The result is cached for a few minutes so a renewed certificate is picked up.
/// </summary>
public sealed class MachineStoreDeviceIdentityProvider : IDeviceIdentityProvider
{
    private const string KeyNamePrefix = "DMS-mTLS-";
    private readonly ILogonConfigProvider _config;
    private readonly TimeSpan _cacheFor;
    private readonly object _gate = new();
    private DeviceIdentity? _cached;
    private DateTime _cachedAt = DateTime.MinValue;

    public MachineStoreDeviceIdentityProvider(ILogonConfigProvider config, TimeSpan? cacheFor = null)
    {
        _config = config;
        _cacheFor = cacheFor ?? TimeSpan.FromMinutes(5);
    }

    public DeviceIdentity? Get()
    {
        lock (_gate)
        {
            bool fresh = DateTime.UtcNow - _cachedAt < _cacheFor;
            if (fresh && (_cached is null || DateTime.UtcNow < _cached.Certificate.NotAfter.ToUniversalTime()))
            {
                return _cached;
            }

            DeviceIdentity? found = Find();
            if (found is not null || _cached is null)
            {
                _cached = found;
            }

            _cachedAt = DateTime.UtcNow;
            return _cached;
        }
    }

    private DeviceIdentity? Find()
    {
        string configured = _config.Current.DeviceId;
        try
        {
            using var store = new X509Store(StoreName.My, StoreLocation.LocalMachine);
            store.Open(OpenFlags.ReadOnly | OpenFlags.OpenExistingOnly);
            X509Certificate2? best = null;
            string bestId = "";
            DateTime now = DateTime.Now;
            foreach (X509Certificate2 candidate in store.Certificates)
            {
                string? id = DeviceIdFromSubject(candidate.Subject);
                bool usable = id is not null
                    && (configured.Length == 0 || string.Equals(configured, id, StringComparison.OrdinalIgnoreCase))
                    && candidate.HasPrivateKey
                    && candidate.NotBefore <= now && now < candidate.NotAfter
                    && HasAgentKey(candidate);
                if (usable && (best is null || candidate.NotBefore > best.NotBefore))
                {
                    best?.Dispose();
                    best = candidate;
                    bestId = id!;
                }
                else
                {
                    candidate.Dispose();
                }
            }

            return best is null ? null : new DeviceIdentity(best, bestId);
        }
        catch (Exception ex) when (ex is CryptographicException or System.Security.SecurityException or IOException)
        {
            return null;
        }
    }

    /// <summary>Extracts the device id from a subject that is exactly <c>CN=&lt;guid&gt;</c>; any other subject is not a DMS device certificate.</summary>
    public static string? DeviceIdFromSubject(string subject)
    {
        const string prefix = "CN=";
        if (!subject.StartsWith(prefix, StringComparison.OrdinalIgnoreCase))
        {
            return null;
        }

        string value = subject[prefix.Length..].Trim();
        return Guid.TryParse(value, out _) ? value : null;
    }

    private static bool HasAgentKey(X509Certificate2 certificate)
    {
        try
        {
            using ECDsa? key = certificate.GetECDsaPrivateKey();
            return key is ECDsaCng cng && cng.Key.KeyName is { } name && name.StartsWith(KeyNamePrefix, StringComparison.Ordinal);
        }
        catch (CryptographicException)
        {
            return false;
        }
    }
}
