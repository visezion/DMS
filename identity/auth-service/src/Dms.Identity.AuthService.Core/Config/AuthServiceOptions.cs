using System.Text.Json.Serialization;
using Dms.Identity.AuthService.Directory;

namespace Dms.Identity.AuthService.Config;

/// <summary>
/// Everything the service reads from <c>appsettings.json</c> and environment variables (section <c>AuthService</c>).
/// The service is built into DMS: the local file only says where to listen and how to reach the backend on loopback. The directory
/// settings below (hosts, DNs, OU, policies, and the OpenLDAP and Samba service-account secrets) normally stay empty here and are
/// delivered by the backend over the loopback channel, kept in memory only (see <see cref="SettingsProvider"/>). Values present
/// here act as defaults for the lab and for tests; whatever the backend delivers overrides them.
/// </summary>
public sealed class AuthServiceOptions
{
    public const string SectionName = "AuthService";

    public ServerOptions Server { get; set; } = new();
    public BackendOptions Backend { get; set; } = new();
    public OpenLdapOptions OpenLdap { get; set; } = new();
    public SambaOptions Samba { get; set; } = new();
    public RateLimitOptions RateLimit { get; set; } = new();
    public ClientCertificateOptions ClientCertificates { get; set; } = new();
}

/// <summary>How the bridge listens (HTTPS with mutual TLS).</summary>
public sealed class ServerOptions
{
    /// <summary>Listen address for the PCs, for example <c>https://0.0.0.0:9443</c> (its own port, next to the DMS web port).</summary>
    public string Listen { get; set; } = "https://0.0.0.0:9443";

    /// <summary>PEM file with the server certificate chain: the DMS internal-CA server certificate (<c>storage/app/pki/deploy/fullchain.pem</c>).</summary>
    public string TlsCertificatePath { get; set; } = "";

    /// <summary>PEM file with the server private key (<c>storage/app/pki/deploy/privkey.pem</c>). Must be readable by the service account only.</summary>
    public string TlsKeyPath { get; set; } = "";

    /// <summary>Only for an encrypted PEM key. Prefer an unencrypted key with file permissions restricted to the service account.</summary>
    public string? TlsKeyPassword { get; set; }

    /// <summary>Maximum request body in bytes. Logon requests are tiny; anything larger is refused.</summary>
    public int MaxRequestBodyBytes { get; set; } = 16 * 1024;

    /// <summary>Upper bound for one whole logon verification, directory calls included. Requests that run longer are answered "unavailable".</summary>
    public int RequestTimeoutMs { get; set; } = 15000;
}

/// <summary>How the service talks to the DMS backend (settings and secrets, events, health). Loopback only.</summary>
public sealed class BackendOptions
{
    /// <summary>Base URL of the backend on this host, for example <c>http://127.0.0.1:8000</c>. Must be a loopback address; anything else is refused at startup.</summary>
    public string BaseUrl { get; set; } = "http://127.0.0.1:8000";

    /// <summary>File holding the local service token, for example <c>storage/app/identity/service.token</c>. Created by the backend; read, never written, by this service.</summary>
    public string TokenFile { get; set; } = "";

    /// <summary>Optional PEM file with the CA for an https loopback URL. Empty means the operating system trust store. Certificate and host-name validation are always on.</summary>
    public string? CaPemPath { get; set; }

    /// <summary>
    /// File for the service's own key pair (sealed secret delivery). Empty means the default: <c>%ProgramData%\DMS\AuthService\service-key.dat</c> on Windows,
    /// <c>/var/lib/dms-auth-service/service-key.dat</c> elsewhere. Created on first start with restricted permissions; never copy or share it.
    /// </summary>
    public string? KeyFile { get; set; }

    /// <summary>Refuse a configuration whose secrets arrive unsealed. Leave off while the backend may still be an older version; turn on once both sides are updated.</summary>
    public bool RequireSealed { get; set; }

    public int ConfigPollSeconds { get; set; } = 60;
    public int HealthIntervalSeconds { get; set; } = 60;
    public int EventBatchSize { get; set; } = 100;
    public int EventQueueCapacity { get; set; } = 5000;
    public int EventFlushSeconds { get; set; } = 5;
    public int RequestTimeoutSeconds { get; set; } = 10;
}

/// <summary>Attribute names used to copy a user from OpenLDAP into Samba AD when auto-provisioning.</summary>
public sealed class AttributeMapOptions
{
    public string GivenName { get; set; } = "givenName";
    public string Surname { get; set; } = "sn";
    public string DisplayName { get; set; } = "displayName";
    public string Mail { get; set; } = "mail";
    public string EmployeeId { get; set; } = "employeeNumber";
}

/// <summary>The OpenLDAP side: where users and their passwords live.</summary>
public sealed class OpenLdapOptions
{
    public List<string> Hosts { get; set; } = new();

    /// <summary>Explicit port. Empty means the default of the encryption mode (636 for ldaps, 389 for starttls and none).</summary>
    public int? Port { get; set; }

    /// <summary><c>ldaps</c> (default), <c>starttls</c> or <c>none</c>. Plain LDAP (<c>none</c>) is refused unless <see cref="AllowInsecure"/> is set (lab only).</summary>
    public string Encryption { get; set; } = DirectoryEncryptionMode.Default;

    /// <summary>Old switch, kept readable for existing configuration: true maps to <c>ldaps</c>, false to <c>none</c>. Prefer <see cref="Encryption"/>.</summary>
    [JsonIgnore]
    public bool UseLdaps
    {
        get => EncryptionMode == DirectoryEncryption.Ldaps;
        set => Encryption = value ? "ldaps" : "none";
    }

    [JsonIgnore] public DirectoryEncryption EncryptionMode => DirectoryEncryptionMode.Parse(Encryption);
    [JsonIgnore] public int EffectivePort => DirectoryEncryptionMode.PortFor(EncryptionMode, Port);
    public bool AllowInsecure { get; set; }

    public string BaseDn { get; set; } = "";

    /// <summary>Attribute holding the logon name, for example <c>uid</c>. It also feeds the sAMAccountName mapping.</summary>
    public string UsernameAttribute { get; set; } = "uid";
    public string UserFilter { get; set; } = "(objectClass=inetOrgPerson)";

    /// <summary>Optional attribute that marks a user as disabled (for example <c>loginShell</c>) and the values that mean disabled.</summary>
    public string? DisabledAttribute { get; set; }
    public List<string> DisabledValues { get; set; } = new();

    public AttributeMapOptions AttributeMap { get; set; } = new();

    /// <summary>Read-only search account. SECRET: delivered by the backend over loopback, memory only.</summary>
    public string SearchDn { get; set; } = "";
    public string SearchPassword { get; set; } = "";

    /// <summary>PEM text of the CA that signed the LDAP server certificates (delivered by the backend as <c>ca_pem</c>). Empty means the operating system trust store.</summary>
    public string? CaPem { get; set; }

    public int ConnectTimeoutMs { get; set; } = 3000;
    public int OperationTimeoutMs { get; set; } = 5000;
    public int PoolSize { get; set; } = 8;
}

/// <summary>The Samba AD side: where the Windows account and its password live.</summary>
public sealed class SambaOptions
{
    /// <summary>All domain controllers of the lab. Used for the health report only.</summary>
    public List<string> Hosts { get; set; } = new();

    /// <summary>The single DC that receives every AD lookup, write and bind test, so a read right after a write never hits replication lag.</summary>
    public string WriteDc { get; set; } = "";

    /// <summary>Explicit port. Empty means the default of the encryption mode (636 for ldaps, 389 for starttls).</summary>
    public int? Port { get; set; }

    /// <summary><c>ldaps</c> (default) or <c>starttls</c>. Passwords are written with <c>unicodePwd</c>, so <c>none</c> is never accepted.</summary>
    public string Encryption { get; set; } = DirectoryEncryptionMode.Default;

    [JsonIgnore] public DirectoryEncryption EncryptionMode => DirectoryEncryptionMode.Parse(Encryption);
    [JsonIgnore] public int EffectivePort => DirectoryEncryptionMode.PortFor(EncryptionMode, Port);

    /// <summary>Kerberos realm, for example <c>DMSLAB.EXAMPLE</c>, and NetBIOS domain, for example <c>DMSLAB</c>.</summary>
    public string Realm { get; set; } = "";
    public string NetbiosDomain { get; set; } = "";

    /// <summary>Domain base DN, for example <c>DC=dmslab,DC=example</c>.</summary>
    public string BaseDn { get; set; } = "";

    /// <summary>The only OU the bridge ever searches in, creates users in or writes to.</summary>
    public string ManagedOu { get; set; } = "";

    /// <summary>Attribute that holds the sync marker <c>dms-pwd:&lt;pwdChangedTime&gt;</c>.</summary>
    public string MarkerAttribute { get; set; } = "adminDescription";
    public bool AutoProvision { get; set; } = true;

    /// <summary>
    /// After the password is written on <see cref="WriteDc"/>, also write it (and the marker) to the other writable DCs, best effort, so Kerberos does not
    /// hit a DC where the new password has not replicated yet. Default on; it does nothing when there is only one DC.
    /// </summary>
    public bool AlignOtherDcs { get; set; } = true;

    /// <summary>The DCs to align besides <see cref="WriteDc"/>. Empty means every entry of <see cref="Hosts"/> except the write DC.</summary>
    public List<string> AlignDcs { get; set; } = new();

    /// <summary>Per-DC budget (connect, bind and write together) for the best-effort alignment. All DCs run in parallel, so this is also the added latency at most.</summary>
    public int AlignDcTimeoutMs { get; set; } = 1500;

    /// <summary>
    /// Optional DN of the global security group that the Samba fine-grained password policy (PSO) applies to. A newly created (or completed) user is added to it
    /// before the first password is set, so that password is already checked against the PSO. Empty means no group handling.
    /// </summary>
    public string PasswordPolicyGroupDn { get; set; } = "";

    /// <summary>Delegated account (Reset password + marker write + create users on the managed OU). SECRET: delivered by the backend over loopback, memory only.</summary>
    public string ResetDn { get; set; } = "";
    public string ResetPassword { get; set; } = "";

    public string? CaPem { get; set; }
    public int ConnectTimeoutMs { get; set; } = 3000;
    public int OperationTimeoutMs { get; set; } = 5000;
    public int PoolSize { get; set; } = 8;
}

public sealed class RateLimitOptions
{
    public int PerUsernamePerMinute { get; set; } = 5;
    public int PerDevicePerMinute { get; set; } = 30;
}

/// <summary>Which device certificates the bridge accepts on <c>/v1/logon/verify</c>.</summary>
public sealed class ClientCertificateOptions
{
    /// <summary>PEM file with the DMS issuing CA (and optionally the root). Used until the backend delivers a CA, and as a fallback if it never does.</summary>
    public string IssuingCaPemPath { get; set; } = "";

    /// <summary>Serial numbers (hex) rejected in addition to the list the backend delivers.</summary>
    public List<string> RevokedSerials { get; set; } = new();
}
