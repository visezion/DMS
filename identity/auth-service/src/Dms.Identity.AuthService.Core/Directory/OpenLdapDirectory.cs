using Dms.Identity.AuthService.Config;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.AuthService.Directory;

/// <summary>The part of an OpenLDAP user entry the bridge needs. Contains no password material.</summary>
public sealed record OpenLdapUser(
    string Dn,
    string Username,
    string? GivenName,
    string? Surname,
    string? DisplayName,
    string? Mail,
    string? EmployeeId,
    string? PwdChangedTime,
    bool Disabled,
    bool Locked,
    bool MustChange,
    bool Expired);

/// <summary>Read access to OpenLDAP users, user binds and the Password Modify operation.</summary>
public interface IOpenLdapDirectory
{
    /// <summary>Finds the user by the configured username attribute with the read-only service account. Returns <c>null</c> when there is no such user.</summary>
    Task<OpenLdapUser?> FindUserAsync(string username, CancellationToken ct);

    /// <summary>Binds as the user on a separate, throw-away connection (never a pooled one). Applies password policy information where available.</summary>
    Task<BindResult> BindUserAsync(OpenLdapUser user, string password, CancellationToken ct);

    /// <summary>Changes the password with the OpenLDAP Password Modify extended operation, authenticated as the user. Throws <see cref="DirectoryException"/> with <see cref="DirectoryErrorKind.ConstraintViolation"/> when policy refuses the new password.</summary>
    Task ChangePasswordAsync(OpenLdapUser user, string oldPassword, string newPassword, CancellationToken ct);

    /// <summary>Probes every configured host once (a bind with the service account) for the health report.</summary>
    Task<IReadOnlyList<HostHealth>> ProbeAsync(CancellationToken ct);
}

public sealed record HostHealth(string Host, bool Ok, long Ms);

/// <summary>
/// OpenLDAP access on top of <see cref="IDirectoryConnection"/>. The service account lives in a shared pool; every user bind
/// uses its own connection so one person's bind can never change the identity of a pooled connection.
/// </summary>
public sealed class OpenLdapDirectory : IOpenLdapDirectory, IDisposable
{
    // Operational attributes of the OpenLDAP password policy overlay. They must be requested by name.
    private const string PwdChangedTime = "pwdChangedTime";
    private const string PwdAccountLockedTime = "pwdAccountLockedTime";
    private const string PwdReset = "pwdReset";
    private const string PwdEndTime = "pwdEndTime";

    private readonly ISettingsProvider _settings;
    private readonly IDirectoryConnectionFactory _factory;
    private readonly ILogger<OpenLdapDirectory> _log;
    private readonly TimeProvider _time;
    private readonly PoolCache _pools;

    public OpenLdapDirectory(ISettingsProvider settings, IDirectoryConnectionFactory factory, ILogger<OpenLdapDirectory> log, TimeProvider? time = null)
    {
        _settings = settings;
        _factory = factory;
        _log = log;
        _time = time ?? TimeProvider.System;
        _pools = new PoolCache(s => new ServiceConnectionPool(
            factory, EndpointFor(s.OpenLdap), s.OpenLdap.SearchDn, s.OpenLdap.SearchPassword, s.OpenLdap.PoolSize, log));
    }

    public async Task<OpenLdapUser?> FindUserAsync(string username, CancellationToken ct)
    {
        var s = _settings.Current;
        var o = s.OpenLdap;
        string filter = $"(&{o.UserFilter}({o.UsernameAttribute}={LdapEncoding.EscapeFilterValue(username)}))";
        var attributes = new List<string>
        {
            o.UsernameAttribute, o.AttributeMap.GivenName, o.AttributeMap.Surname, o.AttributeMap.DisplayName,
            o.AttributeMap.Mail, o.AttributeMap.EmployeeId, PwdChangedTime, PwdAccountLockedTime, PwdReset, PwdEndTime,
        };
        if (!string.IsNullOrEmpty(o.DisabledAttribute))
        {
            attributes.Add(o.DisabledAttribute);
        }

        var entries = await _pools.Get(s).ExecuteAsync(
            c => c.SearchAsync(o.BaseDn, SearchScope.Subtree, filter, attributes, 2, ct), ct).ConfigureAwait(false);

        // Two matches would mean the username is ambiguous: refuse rather than guess.
        if (entries.Count != 1)
        {
            if (entries.Count > 1)
            {
                _log.LogWarning("More than one OpenLDAP entry matches the username attribute; refusing to guess.");
            }

            return null;
        }

        var e = entries[0];
        string name = e.Get(o.UsernameAttribute) ?? username;
        bool disabled = !string.IsNullOrEmpty(o.DisabledAttribute)
            && e.GetAll(o.DisabledAttribute).Any(v => o.DisabledValues.Contains(v, StringComparer.OrdinalIgnoreCase));
        bool mustChange = string.Equals(e.Get(PwdReset), "TRUE", StringComparison.OrdinalIgnoreCase);

        return new OpenLdapUser(
            e.Dn, name,
            e.Get(o.AttributeMap.GivenName), e.Get(o.AttributeMap.Surname), e.Get(o.AttributeMap.DisplayName),
            e.Get(o.AttributeMap.Mail), e.Get(o.AttributeMap.EmployeeId),
            e.Get(PwdChangedTime), disabled,
            Locked: e.Get(PwdAccountLockedTime) is not null,
            MustChange: mustChange,
            Expired: IsInPast(e.Get(PwdEndTime)));
    }

    public async Task<BindResult> BindUserAsync(OpenLdapUser user, string password, CancellationToken ct)
    {
        using var connection = _factory.Create(EndpointFor(_settings.Current.OpenLdap));
        BindResult result;
        try
        {
            result = await connection.BindAsync(user.Dn, password, ct).ConfigureAwait(false);
        }
        catch (DirectoryException ex) when (ex.Kind == DirectoryErrorKind.Unavailable)
        {
            return new BindResult(BindOutcome.Unavailable);
        }

        // The protocol library does not hand back the ppolicy control on a bind, so the password-policy state that was read
        // together with the user entry is used to explain a refusal. A correct password on a locked account is refused by
        // the server with "invalid credentials", which is exactly the case this refines.
        if (result.Outcome == BindOutcome.InvalidCredentials && user.Locked)
        {
            return new BindResult(BindOutcome.AccountLocked, PpolicyError.AccountLocked);
        }

        if (result.Succeeded)
        {
            if (user.Expired)
            {
                return new BindResult(BindOutcome.PasswordExpired, PpolicyError.PasswordExpired);
            }

            if (user.MustChange)
            {
                return new BindResult(BindOutcome.MustChangePassword, PpolicyError.ChangeAfterReset);
            }
        }

        return result;
    }

    public async Task ChangePasswordAsync(OpenLdapUser user, string oldPassword, string newPassword, CancellationToken ct)
    {
        using var connection = _factory.Create(EndpointFor(_settings.Current.OpenLdap));
        var bind = await connection.BindAsync(user.Dn, oldPassword, ct).ConfigureAwait(false);
        if (!bind.Succeeded && bind.Outcome != BindOutcome.MustChangePassword && bind.Outcome != BindOutcome.PasswordExpired)
        {
            throw new DirectoryException(DirectoryErrorKind.InvalidCredentials, "The current password was not accepted.");
        }

        byte[] value = LdapEncoding.EncodePasswordModify(user.Dn, oldPassword, newPassword);
        try
        {
            await connection.ExtendedAsync(LdapEncoding.PasswordModifyOid, value, ct).ConfigureAwait(false);
        }
        finally
        {
            System.Security.Cryptography.CryptographicOperations.ZeroMemory(value);
        }
    }

    public async Task<IReadOnlyList<HostHealth>> ProbeAsync(CancellationToken ct)
    {
        var s = _settings.Current;
        var results = new List<HostHealth>();
        foreach (string host in s.OpenLdap.Hosts)
        {
            results.Add(await ProbeHostAsync(host, s.OpenLdap, ct).ConfigureAwait(false));
        }

        return results;
    }

    private async Task<HostHealth> ProbeHostAsync(string host, OpenLdapOptions s, CancellationToken ct)
    {
        var watch = System.Diagnostics.Stopwatch.StartNew();
        try
        {
            using var connection = _factory.Create(EndpointFor(s) with { Hosts = new[] { host } });
            var bind = await connection.BindAsync(s.SearchDn, s.SearchPassword, ct).ConfigureAwait(false);
            return new HostHealth(host, bind.Succeeded, watch.ElapsedMilliseconds);
        }
        catch (Exception ex) when (ex is DirectoryException or OperationCanceledException)
        {
            return new HostHealth(host, false, watch.ElapsedMilliseconds);
        }
    }

    internal static DirectoryEndpoint EndpointFor(OpenLdapOptions o) => new(
        o.Hosts.ToArray(), o.EffectivePort, o.EncryptionMode, o.CaPem,
        TimeSpan.FromMilliseconds(o.ConnectTimeoutMs), TimeSpan.FromMilliseconds(o.OperationTimeoutMs), o.AllowInsecure);


    /// <summary>LDAP generalized time (for example <c>20260101120000Z</c>) that is already over.</summary>
    private bool IsInPast(string? generalizedTime)
    {
        if (string.IsNullOrEmpty(generalizedTime))
        {
            return false;
        }

        string trimmed = generalizedTime.Split('.', 'Z')[0];
        return DateTimeOffset.TryParseExact(trimmed, "yyyyMMddHHmmss", System.Globalization.CultureInfo.InvariantCulture,
                   System.Globalization.DateTimeStyles.AssumeUniversal, out var when)
               && when <= _time.GetUtcNow();
    }

    public void Dispose() => _pools.Dispose();
}

/// <summary>Keeps one pool per settings version and replaces it when the settings change.</summary>
internal sealed class PoolCache(Func<EffectiveSettings, ServiceConnectionPool> create) : IDisposable
{
    private readonly object _gate = new();
    private int _version = -1;
    private ServiceConnectionPool? _pool;

    public ServiceConnectionPool Get(EffectiveSettings settings)
    {
        lock (_gate)
        {
            if (_pool is null || _version != settings.Version)
            {
                _pool?.Dispose();
                _pool = create(settings);
                _version = settings.Version;
            }

            return _pool;
        }
    }

    public void Dispose()
    {
        lock (_gate)
        {
            _pool?.Dispose();
            _pool = null;
        }
    }
}
