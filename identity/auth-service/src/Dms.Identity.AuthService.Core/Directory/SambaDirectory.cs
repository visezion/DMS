using System.Security.Cryptography;
using Dms.Identity.AuthService.Config;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.AuthService.Directory;

/// <summary>
/// A Samba AD user inside the managed OU. <see cref="Marker"/> is the raw value of the marker attribute, if any.
/// <see cref="ProvisionedByDms"/> is true when the account carries the creation tag the bridge writes in <c>CreateUserAsync</c>
/// (<see cref="SambaDirectory.ProvisionTagAttribute"/> = <see cref="SambaDirectory.ProvisionTagValue"/>); accounts made by an administrator never have it.
/// </summary>
public sealed record SambaUser(string Dn, string SamAccountName, string? Marker, bool Disabled, bool ProvisionedByDms = false);

/// <summary>Outcome of the best-effort write to the other domain controllers. Only counts: never the password.</summary>
public sealed record ReplicaAlignment(int Attempted, int Succeeded, int Failed, long ElapsedMs)
{
    public static readonly ReplicaAlignment None = new(0, 0, 0, 0);
}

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

    /// <summary>
    /// Adds the user to the configured password-policy group (<c>Samba:PasswordPolicyGroupDn</c>) so the first password is checked against the fine-grained policy.
    /// "Already a member" is success. Never throws for a directory problem: a failure is logged (no secret) and <c>false</c> is returned.
    /// Returns <c>true</c> when the user is a member afterwards or when no group is configured.
    /// </summary>
    Task<bool> EnsurePasswordPolicyMembershipAsync(SambaUser user, CancellationToken ct);

    /// <summary>
    /// Writes <c>unicodePwd</c> + marker (+ enable) on every other configured, reachable writable DC in parallel, each within <c>AlignDcTimeoutMs</c>.
    /// Best effort: a failing DC is counted, never thrown. Call it after <see cref="SetPasswordAsync"/> succeeded on the write DC.
    /// </summary>
    Task<ReplicaAlignment> AlignReplicasAsync(SambaUser user, string password, string marker, bool enableAccount, CancellationToken ct);
}

/// <inheritdoc cref="ISambaDirectory"/>
public sealed class SambaDirectory : ISambaDirectory, IDisposable
{
    /// <summary>Attribute and value that mark an account as created by this bridge (a half-provisioned account is told apart from one an administrator disabled).</summary>
    public const string ProvisionTagAttribute = "description";
    public const string ProvisionTagValue = "dms-provisioned";

    private const int NormalAccount = 512;
    private const int NormalAccountDisabled = 514;
    private const int AccountDisabledFlag = 2;

    private readonly ISettingsProvider _settings;
    private readonly IDirectoryConnectionFactory _factory;
    private readonly PoolCache _pools;
    private readonly ILogger<SambaDirectory> _log;
    private readonly object _replicaGate = new();
    private readonly Dictionary<string, (int Version, ServiceConnectionPool Pool)> _replicaPools = new(StringComparer.OrdinalIgnoreCase);

    public SambaDirectory(ISettingsProvider settings, IDirectoryConnectionFactory factory, ILogger<SambaDirectory> log)
    {
        _settings = settings;
        _factory = factory;
        _log = log;
        _pools = new PoolCache(s => new ServiceConnectionPool(
            factory, WriteEndpoint(s.Samba), s.Samba.ResetDn, s.Samba.ResetPassword, s.Samba.PoolSize, log));
    }

    public async Task<SambaUser?> FindUserAsync(string samAccountName, CancellationToken ct)
    {
        var s = _settings.Current;
        var samba = s.Samba;
        string filter = $"(&(objectClass=user)(objectCategory=person)(sAMAccountName={LdapEncoding.EscapeFilterValue(samAccountName)}))";
        var attributes = new[] { "sAMAccountName", "userAccountControl", samba.MarkerAttribute, ProvisionTagAttribute };

        var entries = await _pools.Get(s).ExecuteAsync(
            c => c.SearchAsync(samba.ManagedOu, SearchScope.Subtree, filter, attributes, 2, ct), ct).ConfigureAwait(false);
        if (entries.Count != 1)
        {
            return null;
        }

        var e = entries[0];
        int.TryParse(e.Get("userAccountControl"), out int uac);
        return new SambaUser(e.Dn, e.Get("sAMAccountName") ?? samAccountName, e.Get(samba.MarkerAttribute), (uac & AccountDisabledFlag) != 0,
            string.Equals(e.Get(ProvisionTagAttribute), ProvisionTagValue, StringComparison.Ordinal));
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
            AttributeModification.Text(ProvisionTagAttribute, ModificationKind.Add, ProvisionTagValue),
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

        return new SambaUser(dn, samAccountName, null, true, true);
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

    public async Task<bool> EnsurePasswordPolicyMembershipAsync(SambaUser user, CancellationToken ct)
    {
        var s = _settings.Current;
        string group = s.Samba.PasswordPolicyGroupDn?.Trim() ?? "";
        if (group.Length == 0)
        {
            return true;
        }

        try
        {
            var pool = _pools.Get(s);
            string filter = $"(member={LdapEncoding.EscapeFilterValue(user.Dn)})";
            if (await IsMemberAsync(pool, group, filter, ct).ConfigureAwait(false))
            {
                return true;
            }

            try
            {
                await pool.ExecuteAsync(async c =>
                {
                    await c.ModifyAsync(group, new[] { AttributeModification.Text("member", ModificationKind.Add, user.Dn) }, ct).ConfigureAwait(false);
                    return true;
                }, ct).ConfigureAwait(false);
                return true;
            }
            catch (DirectoryException ex) when (ex.Kind == DirectoryErrorKind.ConstraintViolation)
            {
                // "attribute or value exists" (a concurrent sign-in added it first) arrives as a constraint violation: look again before giving up.
                if (await IsMemberAsync(pool, group, filter, ct).ConfigureAwait(false))
                {
                    return true;
                }

                throw;
            }
        }
        catch (DirectoryException ex)
        {
            _log.LogWarning("Could not add {Sam} to the password policy group ({Kind}); the first password is not checked against the policy and may be refused.", user.SamAccountName, ex.Kind);
            return false;
        }
    }

    private static async Task<bool> IsMemberAsync(ServiceConnectionPool pool, string group, string filter, CancellationToken ct) =>
        (await pool.ExecuteAsync(c => c.SearchAsync(group, SearchScope.Base, filter, new[] { "member" }, 1, ct), ct).ConfigureAwait(false)).Count > 0;

    public async Task<ReplicaAlignment> AlignReplicasAsync(SambaUser user, string password, string marker, bool enableAccount, CancellationToken ct)
    {
        var s = _settings.Current;
        var hosts = ReplicaHosts(s.Samba);
        if (hosts.Count == 0 || !DirectoryEncryptionMode.IsEncrypted(s.Samba.EncryptionMode))
        {
            return ReplicaAlignment.None;
        }

        var watch = System.Diagnostics.Stopwatch.StartNew();
        var timeout = TimeSpan.FromMilliseconds(s.Samba.AlignDcTimeoutMs);
        var tasks = hosts.Select(host => WriteReplicaAsync(s, host, user, password, marker, enableAccount, timeout, ct)).ToArray();
        bool[] results = await Task.WhenAll(tasks).ConfigureAwait(false);
        int ok = results.Count(r => r);
        return new ReplicaAlignment(hosts.Count, ok, hosts.Count - ok, watch.ElapsedMilliseconds);
    }

    private async Task<bool> WriteReplicaAsync(EffectiveSettings s, string host, SambaUser user, string password, string marker, bool enableAccount, TimeSpan timeout, CancellationToken ct)
    {
        byte[] unicodePwd = LdapEncoding.EncodeUnicodePwd(password);
        try
        {
            using var cts = CancellationTokenSource.CreateLinkedTokenSource(ct);
            cts.CancelAfter(timeout);
            var changes = new List<AttributeModification>
            {
                new("unicodePwd", ModificationKind.Replace, new[] { unicodePwd }),
                AttributeModification.Text(s.Samba.MarkerAttribute, ModificationKind.Replace, marker),
            };
            if (enableAccount)
            {
                changes.Add(AttributeModification.Text("userAccountControl", ModificationKind.Replace, NormalAccount.ToString()));
            }

            var pool = ReplicaPool(s, host);
            await pool.ExecuteAsync(async c =>
            {
                await c.ModifyAsync(user.Dn, changes, cts.Token).ConfigureAwait(false);
                return true;
            }, cts.Token).ConfigureAwait(false);
            return true;
        }
        catch (Exception ex) when (ex is DirectoryException or OperationCanceledException or ObjectDisposedException)
        {
            // Only the kind is logged (never the password); replication of the primary write is the fallback.
            _log.LogWarning("Could not align the password on replica DC {Host} ({Kind}); relying on replication.", host, ex is DirectoryException d ? d.Kind.ToString() : ex.GetType().Name);
            return false;
        }
        finally
        {
            CryptographicOperations.ZeroMemory(unicodePwd);
        }
    }

    /// <summary>The other writable DCs to align: the explicit list, else every known DC, without the write DC itself.</summary>
    internal static IReadOnlyList<string> ReplicaHosts(SambaOptions o)
    {
        if (!o.AlignOtherDcs)
        {
            return Array.Empty<string>();
        }

        var source = o.AlignDcs.Count > 0 ? o.AlignDcs : o.Hosts;
        return source.Where(h => !string.IsNullOrWhiteSpace(h)).Select(h => h.Trim())
            .Where(h => !h.Equals(o.WriteDc.Trim(), StringComparison.OrdinalIgnoreCase))
            .Distinct(StringComparer.OrdinalIgnoreCase).ToList();
    }

    private ServiceConnectionPool ReplicaPool(EffectiveSettings s, string host)
    {
        lock (_replicaGate)
        {
            if (_replicaPools.TryGetValue(host, out var existing))
            {
                if (existing.Version == s.Version)
                {
                    return existing.Pool;
                }

                existing.Pool.Dispose();
            }

            var endpoint = WriteEndpoint(s.Samba) with
            {
                Hosts = new[] { host },
                ConnectTimeout = TimeSpan.FromMilliseconds(Math.Min(s.Samba.ConnectTimeoutMs, s.Samba.AlignDcTimeoutMs)),
                OperationTimeout = TimeSpan.FromMilliseconds(Math.Min(s.Samba.OperationTimeoutMs, s.Samba.AlignDcTimeoutMs)),
            };
            var pool = new ServiceConnectionPool(_factory, endpoint, s.Samba.ResetDn, s.Samba.ResetPassword, 2, _log);
            _replicaPools[host] = (s.Version, pool);
            return pool;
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

    public void Dispose()
    {
        _pools.Dispose();
        lock (_replicaGate)
        {
            foreach (var (_, pool) in _replicaPools.Values)
            {
                pool.Dispose();
            }

            _replicaPools.Clear();
        }
    }
}
