using System.Security.Cryptography;
using Dms.Identity.AuthService.Config;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.AuthService.Directory;

/// <summary>A Samba AD user inside the managed OU. <see cref="Marker"/> is the raw value of the marker attribute, if any.</summary>
public sealed record SambaUser(string Dn, string SamAccountName, string? Marker, bool Disabled);

public sealed record DcHealth(string Host, bool Ok, long Ms, bool? ReplicationOk);

/// <summary>Samba AD access: lookup, creation and password alignment inside the managed OU, all on the configured write DC.</summary>
public interface ISambaDirectory
{
    /// <summary>Finds the user by sAMAccountName inside the managed OU only.</summary>
    Task<SambaUser?> FindUserAsync(string samAccountName, CancellationToken ct);

    /// <summary>Creates a disabled account without a password in the managed OU. Throws <see cref="DirectoryException"/> (<c>AlreadyExists</c>) if the name is taken, for example outside the OU.</summary>
    Task<SambaUser> CreateUserAsync(string samAccountName, OpenLdapUser source, CancellationToken ct);

    /// <summary>Sets <c>unicodePwd</c> and writes the marker in one modify; optionally enables the account in the same request.</summary>
    Task SetPasswordAsync(SambaUser user, string password, string marker, bool enableAccount, CancellationToken ct);

    /// <summary>Tries a bind as the AD user with the typed password. <c>true</c> means the password is already correct in AD.</summary>
    Task<bool> TestBindAsync(SambaUser user, string password, CancellationToken ct);

    Task<IReadOnlyList<DcHealth>> ProbeAsync(CancellationToken ct);
}

/// <inheritdoc cref="ISambaDirectory"/>
public sealed class SambaDirectory : ISambaDirectory, IDisposable
{
    private const int NormalAccount = 512;
    private const int NormalAccountDisabled = 514;
    private const int AccountDisabledFlag = 2;

    private readonly ISettingsProvider _settings;
    private readonly IDirectoryConnectionFactory _factory;
    private readonly PoolCache _pools;

    public SambaDirectory(ISettingsProvider settings, IDirectoryConnectionFactory factory, ILogger<SambaDirectory> log)
    {
        _settings = settings;
        _factory = factory;
        _pools = new PoolCache(s => new ServiceConnectionPool(
            factory, WriteEndpoint(s.Samba), s.Samba.ResetDn, s.Samba.ResetPassword, s.Samba.PoolSize, log));
    }

    public async Task<SambaUser?> FindUserAsync(string samAccountName, CancellationToken ct)
    {
        var s = _settings.Current;
        var samba = s.Samba;
        string filter = $"(&(objectClass=user)(objectCategory=person)(sAMAccountName={LdapEncoding.EscapeFilterValue(samAccountName)}))";
        var attributes = new[] { "sAMAccountName", "userAccountControl", samba.MarkerAttribute };

        var entries = await _pools.Get(s).ExecuteAsync(
            c => c.SearchAsync(samba.ManagedOu, SearchScope.Subtree, filter, attributes, 2, ct), ct).ConfigureAwait(false);
        if (entries.Count != 1)
        {
            return null;
        }

        var e = entries[0];
        int.TryParse(e.Get("userAccountControl"), out int uac);
        return new SambaUser(e.Dn, e.Get("sAMAccountName") ?? samAccountName, e.Get(samba.MarkerAttribute), (uac & AccountDisabledFlag) != 0);
    }

    public async Task<SambaUser> CreateUserAsync(string samAccountName, OpenLdapUser source, CancellationToken ct)
    {
        var s = _settings.Current;
        var samba = s.Samba;
        string dn = $"CN={LdapEncoding.EscapeDnValue(samAccountName)},{samba.ManagedOu}";

        var attributes = new List<AttributeModification>
        {
            AttributeModification.Text("objectClass", ModificationKind.Add, "top", "person", "organizationalPerson", "user"),
            AttributeModification.Text("sAMAccountName", ModificationKind.Add, samAccountName),
            AttributeModification.Text("userPrincipalName", ModificationKind.Add, $"{samAccountName}@{samba.Realm.ToLowerInvariant()}"),
            AttributeModification.Text("userAccountControl", ModificationKind.Add, NormalAccountDisabled.ToString()),
        };
        AddIfPresent(attributes, "givenName", source.GivenName);
        AddIfPresent(attributes, "sn", source.Surname);
        AddIfPresent(attributes, "displayName", source.DisplayName);
        AddIfPresent(attributes, "mail", source.Mail);
        AddIfPresent(attributes, "employeeID", source.EmployeeId);

        await _pools.Get(s).ExecuteAsync(async c =>
        {
            await c.AddAsync(dn, attributes, ct).ConfigureAwait(false);
            return true;
        }, ct).ConfigureAwait(false);

        return new SambaUser(dn, samAccountName, null, true);
    }

    public async Task SetPasswordAsync(SambaUser user, string password, string marker, bool enableAccount, CancellationToken ct)
    {
        var s = _settings.Current;
        if (!DirectoryEncryptionMode.IsEncrypted(s.Samba.EncryptionMode))
        {
            // unicodePwd must never travel in clear text; refuse before the password is even encoded.
            throw new DirectoryException(DirectoryErrorKind.Other, "Refusing to write a password over an unencrypted connection (Samba:Encryption must be ldaps or starttls).");
        }

        byte[] unicodePwd = LdapEncoding.EncodeUnicodePwd(password);
        try
        {
            var changes = new List<AttributeModification>
            {
                new("unicodePwd", ModificationKind.Replace, new[] { unicodePwd }),
                AttributeModification.Text(s.Samba.MarkerAttribute, ModificationKind.Replace, marker),
            };
            if (enableAccount)
            {
                changes.Add(AttributeModification.Text("userAccountControl", ModificationKind.Replace, NormalAccount.ToString()));
            }

            await _pools.Get(s).ExecuteAsync(async c =>
            {
                await c.ModifyAsync(user.Dn, changes, ct).ConfigureAwait(false);
                return true;
            }, ct).ConfigureAwait(false);
        }
        finally
        {
            // The password in UTF-16: wipe it as soon as the request has been sent (or has failed).
            CryptographicOperations.ZeroMemory(unicodePwd);
        }
    }

    public async Task<bool> TestBindAsync(SambaUser user, string password, CancellationToken ct)
    {
        using var connection = _factory.Create(WriteEndpoint(_settings.Current.Samba));
        var result = await connection.BindAsync(user.Dn, password, ct).ConfigureAwait(false);
        if (result.Outcome == BindOutcome.Unavailable)
        {
            throw new DirectoryException(DirectoryErrorKind.Unavailable, "The domain controller could not be reached for the bind test.");
        }

        return result.Succeeded;
    }

    public async Task<IReadOnlyList<DcHealth>> ProbeAsync(CancellationToken ct)
    {
        var s = _settings.Current;
        var results = new List<DcHealth>();
        foreach (string host in s.Samba.Hosts.Append(s.Samba.WriteDc).Distinct(StringComparer.OrdinalIgnoreCase))
        {
            var watch = System.Diagnostics.Stopwatch.StartNew();
            bool ok;
            try
            {
                using var connection = _factory.Create(WriteEndpoint(s.Samba) with { Hosts = new[] { host } });
                ok = (await connection.BindAsync(s.Samba.ResetDn, s.Samba.ResetPassword, ct).ConfigureAwait(false)).Succeeded;
            }
            catch (Exception ex) when (ex is DirectoryException or OperationCanceledException)
            {
                ok = false;
            }

            // Replication health needs the DC's own tooling (samba-tool drs showrepl); the bridge does not guess it.
            results.Add(new DcHealth(host, ok, watch.ElapsedMilliseconds, null));
        }

        return results;
    }

    private static void AddIfPresent(List<AttributeModification> list, string name, string? value)
    {
        if (!string.IsNullOrWhiteSpace(value))
        {
            list.Add(AttributeModification.Text(name, ModificationKind.Add, value));
        }
    }

    internal static DirectoryEndpoint WriteEndpoint(SambaOptions o) => new(
        new[] { o.WriteDc }, o.EffectivePort, o.EncryptionMode, o.CaPem,
        TimeSpan.FromMilliseconds(o.ConnectTimeoutMs), TimeSpan.FromMilliseconds(o.OperationTimeoutMs));

    public void Dispose() => _pools.Dispose();
}
