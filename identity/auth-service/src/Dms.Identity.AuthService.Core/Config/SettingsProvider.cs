using System.Text.Json;
using System.Text.Json.Serialization;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.AuthService.Config;

/// <summary>
/// The settings the backend delivers over loopback from <c>GET /api/v1/identity/service/config</c>, secrets included (held in memory only). Every field is optional;
/// what is missing falls back to the local file.
/// </summary>
public sealed class RemoteConfig
{
    [JsonPropertyName("bridge_id")] public string? BridgeId { get; set; }
    [JsonPropertyName("openldap")] public RemoteOpenLdap? OpenLdap { get; set; }
    [JsonPropertyName("samba")] public RemoteSamba? Samba { get; set; }
    [JsonPropertyName("rate_limits")] public RemoteRateLimits? RateLimits { get; set; }
    [JsonPropertyName("revoked_serials")] public List<string>? RevokedSerials { get; set; }
    [JsonPropertyName("ca_pem")] public string? CaPem { get; set; }

    /// <summary>Backend's id of this service (sealed deliveries only).</summary>
    [JsonPropertyName("service_id")] public string? ServiceId { get; set; }

    /// <summary>True while an administrator has asked for a key rotation: the service creates a new key and registers it.</summary>
    [JsonPropertyName("key_rotation")] public bool? KeyRotation { get; set; }

    /// <summary>The secret fields, encrypted to the service key (see <see cref="Security.SealedSecrets"/>). Absent from a legacy (unsealed) delivery.</summary>
    [JsonPropertyName("sealed")] public Security.SealedEnvelope? Sealed { get; set; }

    public sealed class RemoteOpenLdap
    {
        [JsonPropertyName("hosts")] public List<string>? Hosts { get; set; }
        [JsonPropertyName("port")] public int? Port { get; set; }
        [JsonPropertyName("encryption")] public string? Encryption { get; set; }
        [JsonPropertyName("base_dn")] public string? BaseDn { get; set; }
        [JsonPropertyName("username_attribute")] public string? UsernameAttribute { get; set; }
        [JsonPropertyName("user_filter")] public string? UserFilter { get; set; }
        [JsonPropertyName("disabled_attribute")] public string? DisabledAttribute { get; set; }
        [JsonPropertyName("disabled_values")] public List<string>? DisabledValues { get; set; }
        [JsonPropertyName("attribute_map")] public RemoteAttributeMap? AttributeMap { get; set; }
        [JsonPropertyName("search_dn")] public string? SearchDn { get; set; }
        [JsonPropertyName("search_password")] public string? SearchPassword { get; set; }
        [JsonPropertyName("ca_pem")] public string? CaPem { get; set; }
    }

    public sealed class RemoteAttributeMap
    {
        [JsonPropertyName("given_name")] public string? GivenName { get; set; }
        [JsonPropertyName("surname")] public string? Surname { get; set; }
        [JsonPropertyName("display_name")] public string? DisplayName { get; set; }
        [JsonPropertyName("mail")] public string? Mail { get; set; }
        [JsonPropertyName("employee_id")] public string? EmployeeId { get; set; }
    }

    public sealed class RemoteSamba
    {
        [JsonPropertyName("hosts")] public List<string>? Hosts { get; set; }
        [JsonPropertyName("write_dc")] public string? WriteDc { get; set; }
        [JsonPropertyName("port")] public int? Port { get; set; }
        [JsonPropertyName("encryption")] public string? Encryption { get; set; }
        [JsonPropertyName("realm")] public string? Realm { get; set; }
        [JsonPropertyName("netbios_domain")] public string? NetbiosDomain { get; set; }
        [JsonPropertyName("base_dn")] public string? BaseDn { get; set; }
        [JsonPropertyName("managed_ou")] public string? ManagedOu { get; set; }
        [JsonPropertyName("marker_attribute")] public string? MarkerAttribute { get; set; }
        [JsonPropertyName("auto_provision")] public bool? AutoProvision { get; set; }
        [JsonPropertyName("align_other_dcs")] public bool? AlignOtherDcs { get; set; }
        [JsonPropertyName("align_dcs")] public List<string>? AlignDcs { get; set; }
        [JsonPropertyName("align_dc_timeout_ms")] public int? AlignDcTimeoutMs { get; set; }
        [JsonPropertyName("password_policy_group_dn")] public string? PasswordPolicyGroupDn { get; set; }
        [JsonPropertyName("reset_dn")] public string? ResetDn { get; set; }
        [JsonPropertyName("reset_password")] public string? ResetPassword { get; set; }
        [JsonPropertyName("ca_pem")] public string? CaPem { get; set; }
    }

    public sealed class RemoteRateLimits
    {
        [JsonPropertyName("per_username_per_minute")] public int? PerUsernamePerMinute { get; set; }
        [JsonPropertyName("per_device_per_minute")] public int? PerDevicePerMinute { get; set; }
    }
}

/// <summary>One immutable snapshot of the settings in force: local file overlaid with the backend's non-secret values.</summary>
public sealed class EffectiveSettings
{
    /// <summary>Increases whenever a new snapshot is applied. Directory pools use it to know when to reconnect.</summary>
    public int Version { get; init; }
    public required OpenLdapOptions OpenLdap { get; init; }
    public required SambaOptions Samba { get; init; }
    public required RateLimitOptions RateLimit { get; init; }

    /// <summary>Normalised (lower-case hex, no separators, no leading zeros) revoked device certificate serials.</summary>
    public required IReadOnlySet<string> RevokedSerials { get; init; }

    /// <summary>PEM text of the DMS issuing CA in force (backend value, else the local file), or <c>null</c> when none is available.</summary>
    public string? IssuingCaPem { get; init; }
    public string? BridgeId { get; init; }

    /// <summary>True when the directory settings and secrets in this snapshot pass validation. Until then logon requests are answered "unavailable".</summary>
    public bool Configured { get; init; }
}

/// <summary>Source of the current settings. Read on every request; cheap and lock-free.</summary>
public interface ISettingsProvider
{
    EffectiveSettings Current { get; }
}

/// <summary>
/// Holds the effective settings. Starts from the local configuration and swaps in a new snapshot when the backend delivers
/// valid changes. Invalid backend values are rejected as a whole and the previous snapshot stays in force.
/// </summary>
public sealed class SettingsProvider : ISettingsProvider
{
    private readonly AuthServiceOptions _local;
    private readonly ILogger<SettingsProvider> _log;
    private readonly object _gate = new();
    private EffectiveSettings _current;

    public SettingsProvider(AuthServiceOptions local, ILogger<SettingsProvider> log)
    {
        _local = local;
        _log = log;
        _current = Build(local, null, 1);
    }

    public EffectiveSettings Current => Volatile.Read(ref _current);

    /// <summary>Overlays a backend config on the local one. Returns <c>false</c> (and keeps the old settings) if the result would be invalid.</summary>
    public bool Apply(RemoteConfig remote)
    {
        lock (_gate)
        {
            var candidate = Build(_local, remote, _current.Version + 1);
            var problems = OptionsValidator.ValidateEffective(candidate.OpenLdap, candidate.Samba, candidate.RateLimit);
            if (problems.Count > 0)
            {
                _log.LogWarning("Ignoring backend settings because they are invalid: {Problems}", string.Join("; ", problems));
                return false;
            }

            Volatile.Write(ref _current, candidate);
            _log.LogInformation("Applied backend settings (version {Version}).", candidate.Version);
            return true;
        }
    }

    /// <summary>Normalises a certificate serial so values from the backend, the config file and the certificate compare equal.</summary>
    public static string NormaliseSerial(string serial)
    {
        string s = new(serial.Where(Uri.IsHexDigit).ToArray());
        s = s.TrimStart('0').ToLowerInvariant();
        return s.Length == 0 ? "0" : s;
    }

    private static EffectiveSettings Build(AuthServiceOptions local, RemoteConfig? remote, int version)
    {
        var ldap = Clone(local.OpenLdap);
        var samba = Clone(local.Samba);
        var rate = Clone(local.RateLimit);
        var revoked = new HashSet<string>(local.ClientCertificates.RevokedSerials.Select(NormaliseSerial));
        string? caPem = null;
        if (!string.IsNullOrWhiteSpace(local.ClientCertificates.IssuingCaPemPath) && File.Exists(local.ClientCertificates.IssuingCaPemPath))
        {
            caPem = File.ReadAllText(local.ClientCertificates.IssuingCaPemPath);
        }

        if (remote is not null)
        {
            if (remote.OpenLdap is { } l)
            {
                if (l.Hosts is { Count: > 0 }) ldap.Hosts = l.Hosts;
                ldap.Port = l.Port ?? ldap.Port;
                ldap.Encryption = string.IsNullOrWhiteSpace(l.Encryption) ? ldap.Encryption : l.Encryption;
                ldap.BaseDn = l.BaseDn ?? ldap.BaseDn;
                ldap.UsernameAttribute = l.UsernameAttribute ?? ldap.UsernameAttribute;
                ldap.UserFilter = l.UserFilter ?? ldap.UserFilter;
                ldap.DisabledAttribute = l.DisabledAttribute ?? ldap.DisabledAttribute;
                ldap.SearchDn = l.SearchDn ?? ldap.SearchDn;
                ldap.SearchPassword = l.SearchPassword ?? ldap.SearchPassword;
                ldap.CaPem = l.CaPem ?? ldap.CaPem;
                if (l.DisabledValues is not null) ldap.DisabledValues = l.DisabledValues;
                if (l.AttributeMap is { } m)
                {
                    ldap.AttributeMap.GivenName = m.GivenName ?? ldap.AttributeMap.GivenName;
                    ldap.AttributeMap.Surname = m.Surname ?? ldap.AttributeMap.Surname;
                    ldap.AttributeMap.DisplayName = m.DisplayName ?? ldap.AttributeMap.DisplayName;
                    ldap.AttributeMap.Mail = m.Mail ?? ldap.AttributeMap.Mail;
                    ldap.AttributeMap.EmployeeId = m.EmployeeId ?? ldap.AttributeMap.EmployeeId;
                }
            }

            if (remote.Samba is { } s)
            {
                if (s.Hosts is { Count: > 0 }) samba.Hosts = s.Hosts;
                samba.WriteDc = s.WriteDc ?? samba.WriteDc;
                samba.Port = s.Port ?? samba.Port;
                samba.Encryption = string.IsNullOrWhiteSpace(s.Encryption) ? samba.Encryption : s.Encryption;
                samba.Realm = s.Realm ?? samba.Realm;
                samba.NetbiosDomain = s.NetbiosDomain ?? samba.NetbiosDomain;
                samba.BaseDn = s.BaseDn ?? samba.BaseDn;
                samba.ManagedOu = s.ManagedOu ?? samba.ManagedOu;
                samba.MarkerAttribute = s.MarkerAttribute ?? samba.MarkerAttribute;
                samba.AutoProvision = s.AutoProvision ?? samba.AutoProvision;
                samba.AlignOtherDcs = s.AlignOtherDcs ?? samba.AlignOtherDcs;
                if (s.AlignDcs is not null) samba.AlignDcs = s.AlignDcs;
                samba.AlignDcTimeoutMs = s.AlignDcTimeoutMs ?? samba.AlignDcTimeoutMs;
                samba.PasswordPolicyGroupDn = s.PasswordPolicyGroupDn?.Trim() ?? samba.PasswordPolicyGroupDn;
                samba.ResetDn = s.ResetDn ?? samba.ResetDn;
                samba.ResetPassword = s.ResetPassword ?? samba.ResetPassword;
                samba.CaPem = s.CaPem ?? samba.CaPem;
            }

            if (remote.RateLimits is { } r)
            {
                rate.PerUsernamePerMinute = r.PerUsernamePerMinute ?? rate.PerUsernamePerMinute;
                rate.PerDevicePerMinute = r.PerDevicePerMinute ?? rate.PerDevicePerMinute;
            }

            if (remote.RevokedSerials is not null)
            {
                revoked.UnionWith(remote.RevokedSerials.Select(NormaliseSerial));
            }

            if (!string.IsNullOrWhiteSpace(remote.CaPem))
            {
                caPem = remote.CaPem;
            }
        }

        return new EffectiveSettings
        {
            Version = version,
            OpenLdap = ldap,
            Samba = samba,
            RateLimit = rate,
            RevokedSerials = revoked,
            IssuingCaPem = caPem,
            BridgeId = remote?.BridgeId,
            Configured = OptionsValidator.ValidateEffective(ldap, samba, rate).Count == 0,
        };
    }

    private static T Clone<T>(T value) => JsonSerializer.Deserialize<T>(JsonSerializer.Serialize(value))!;
}
