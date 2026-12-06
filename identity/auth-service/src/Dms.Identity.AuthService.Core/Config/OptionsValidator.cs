using Dms.Identity.AuthService.Directory;
using Dms.Identity.AuthService.Security;

namespace Dms.Identity.AuthService.Config;

/// <summary>Raised at startup when the configuration is unusable. The message lists every problem found, one per line, so an administrator can fix them in one go.</summary>
public sealed class ConfigurationException(IReadOnlyList<string> problems)
    : Exception("The bridge configuration is invalid:" + Environment.NewLine + string.Join(Environment.NewLine, problems.Select(p => " - " + p)))
{
    public IReadOnlyList<string> Problems { get; } = problems;
}

/// <summary>Checks the configuration and returns plain-English problems. Never echoes a secret value, only says that it is missing.</summary>
public static class OptionsValidator
{
    /// <summary>Validates the local file/environment configuration. Directory settings may legitimately come from the backend, so they are only required locally in standalone mode.</summary>
    public static IReadOnlyList<string> Validate(AuthServiceOptions o)
    {
        var problems = new List<string>();

        // Directory settings and secrets arrive from the backend after start-up, so they are validated when applied
        // (ValidateEffective), not here. Until valid settings arrive the service answers "unavailable".
        ValidateServer(o.Server, problems);
        ValidateBackend(o.Backend, problems);
        ValidateRateLimit(o.RateLimit, problems);

        if (!string.IsNullOrWhiteSpace(o.ClientCertificates.IssuingCaPemPath) && !File.Exists(o.ClientCertificates.IssuingCaPemPath))
        {
            problems.Add($"ClientCertificates:IssuingCaPemPath points to a file that does not exist: {o.ClientCertificates.IssuingCaPemPath}");
        }

        if (!string.IsNullOrWhiteSpace(o.Backend.CaPemPath) && !File.Exists(o.Backend.CaPemPath))
        {
            problems.Add($"Backend:CaPemPath points to a file that does not exist: {o.Backend.CaPemPath}");
        }

        return problems;
    }

    /// <summary>Validates the merged settings (local plus backend) before they are put into use. A bad backend value must never replace working settings.</summary>
    public static IReadOnlyList<string> ValidateEffective(OpenLdapOptions openLdap, SambaOptions samba, RateLimitOptions rateLimit)
    {
        var problems = new List<string>();
        ValidateDirectory(openLdap, samba, problems);
        ValidateSecrets(openLdap, samba, problems);
        ValidateRateLimit(rateLimit, problems);
        return problems;
    }

    public static void ThrowIfInvalid(AuthServiceOptions o)
    {
        var problems = Validate(o);
        if (problems.Count > 0)
        {
            throw new ConfigurationException(problems);
        }
    }

    private static void ValidateServer(ServerOptions s, List<string> problems)
    {
        if (!Uri.TryCreate(s.Listen, UriKind.Absolute, out var uri) || uri.Scheme != Uri.UriSchemeHttps)
        {
            problems.Add("Server:Listen must be an https URL such as https://0.0.0.0:8443 (the bridge only serves TLS).");
        }

        if (string.IsNullOrWhiteSpace(s.TlsCertificatePath) || !File.Exists(s.TlsCertificatePath))
        {
            problems.Add("Server:TlsCertificatePath must point to the PEM server certificate file.");
        }

        if (string.IsNullOrWhiteSpace(s.TlsKeyPath) || !File.Exists(s.TlsKeyPath))
        {
            problems.Add("Server:TlsKeyPath must point to the PEM private key file.");
        }

        if (s.RequestTimeoutMs is < 1000 or > 120000)
        {
            problems.Add("Server:RequestTimeoutMs must be between 1000 and 120000.");
        }

        if (s.MaxRequestBodyBytes is < 1024 or > 1024 * 1024)
        {
            problems.Add("Server:MaxRequestBodyBytes must be between 1024 and 1048576.");
        }
    }

    private static void ValidateBackend(BackendOptions b, List<string> problems)
    {
        // Secrets and settings travel over this channel, so it must never leave the machine.
        if (!Uri.TryCreate(b.BaseUrl, UriKind.Absolute, out var uri)
            || (uri.Scheme != Uri.UriSchemeHttp && uri.Scheme != Uri.UriSchemeHttps)
            || !LoopbackGuard.IsLoopback(uri))
        {
            problems.Add("Backend:BaseUrl must be a loopback http(s) URL such as http://127.0.0.1:8000; the service refuses to fetch its configuration over the network.");
        }

        // The token file is created by the backend and may appear a little after this service starts, so only the path is checked.
        if (string.IsNullOrWhiteSpace(b.TokenFile))
        {
            problems.Add("Backend:TokenFile is required (the local service token file written by DMS, for example storage/app/identity/service.token).");
        }

        if (b.ConfigPollSeconds < 5) problems.Add("Backend:ConfigPollSeconds must be at least 5.");
        if (b.HealthIntervalSeconds < 5) problems.Add("Backend:HealthIntervalSeconds must be at least 5.");
        if (b.EventBatchSize is < 1 or > 1000) problems.Add("Backend:EventBatchSize must be between 1 and 1000.");
        if (b.EventQueueCapacity < 10) problems.Add("Backend:EventQueueCapacity must be at least 10.");
        if (b.EventFlushSeconds < 1) problems.Add("Backend:EventFlushSeconds must be at least 1.");
        if (b.RequestTimeoutSeconds < 1) problems.Add("Backend:RequestTimeoutSeconds must be at least 1.");
    }

    private static void ValidateSecrets(OpenLdapOptions ldap, SambaOptions samba, List<string> problems)
    {
        // Only presence is checked; the values are never repeated in a message.
        if (string.IsNullOrWhiteSpace(ldap.SearchDn)) problems.Add("OpenLdap:SearchDn (read-only search account) is required.");
        if (string.IsNullOrEmpty(ldap.SearchPassword)) problems.Add("OpenLdap:SearchPassword is required (configure it in DMS Integrations; the backend delivers it).");
        if (string.IsNullOrWhiteSpace(samba.ResetDn)) problems.Add("Samba:ResetDn (delegated account) is required.");
        if (string.IsNullOrEmpty(samba.ResetPassword)) problems.Add("Samba:ResetPassword is required (configure it in DMS Integrations; the backend delivers it).");
    }

    private static void ValidateRateLimit(RateLimitOptions r, List<string> problems)
    {
        if (r.PerUsernamePerMinute < 1) problems.Add("RateLimit:PerUsernamePerMinute must be at least 1.");
        if (r.PerDevicePerMinute < 1) problems.Add("RateLimit:PerDevicePerMinute must be at least 1.");
    }

    private static void ValidateDirectory(OpenLdapOptions ldap, SambaOptions samba, List<string> problems)
    {
        if (ldap.Hosts.Count == 0 || ldap.Hosts.Any(string.IsNullOrWhiteSpace)) problems.Add("OpenLdap:Hosts needs at least one host name.");
        if (ldap.Port is < 1 or > 65535) problems.Add("OpenLdap:Port must be between 1 and 65535 (leave it empty for the default of the encryption mode).");
        if (!DirectoryEncryptionMode.TryParse(ldap.Encryption, out _)) problems.Add("OpenLdap:Encryption must be ldaps, starttls or none.");
        else if (ldap.EncryptionMode == DirectoryEncryption.None && !ldap.AllowInsecure) problems.Add("OpenLdap:Encryption is none; plain LDAP is refused unless OpenLdap:AllowInsecure is true (lab only).");
        if (string.IsNullOrWhiteSpace(ldap.BaseDn)) problems.Add("OpenLdap:BaseDn is required.");
        if (!IsAttributeName(ldap.UsernameAttribute)) problems.Add("OpenLdap:UsernameAttribute is not a valid attribute name.");
        if (!IsFilter(ldap.UserFilter)) problems.Add("OpenLdap:UserFilter must be a parenthesised LDAP filter such as (objectClass=inetOrgPerson).");
        if (ldap.DisabledAttribute is not null && !IsAttributeName(ldap.DisabledAttribute)) problems.Add("OpenLdap:DisabledAttribute is not a valid attribute name.");
        CheckTimeouts("OpenLdap", ldap.ConnectTimeoutMs, ldap.OperationTimeoutMs, ldap.PoolSize, problems);

        foreach (string a in new[] { ldap.AttributeMap.GivenName, ldap.AttributeMap.Surname, ldap.AttributeMap.DisplayName, ldap.AttributeMap.Mail, ldap.AttributeMap.EmployeeId })
        {
            if (!IsAttributeName(a))
            {
                problems.Add("OpenLdap:AttributeMap contains an invalid attribute name.");
                break;
            }
        }

        if (samba.Hosts.Count == 0 || samba.Hosts.Any(string.IsNullOrWhiteSpace)) problems.Add("Samba:Hosts needs at least one domain controller.");
        if (string.IsNullOrWhiteSpace(samba.WriteDc)) problems.Add("Samba:WriteDc is required (the one DC that receives password writes).");
        if (samba.Port is < 1 or > 65535) problems.Add("Samba:Port must be between 1 and 65535 (leave it empty for the default of the encryption mode).");
        if (!DirectoryEncryptionMode.TryParse(samba.Encryption, out var sambaMode)) problems.Add("Samba:Encryption must be ldaps or starttls.");
        else if (sambaMode == DirectoryEncryption.None) problems.Add("Samba:Encryption is none; passwords are written to Samba AD, so the connection must be encrypted (ldaps or starttls).");
        if (string.IsNullOrWhiteSpace(samba.Realm)) problems.Add("Samba:Realm is required (for example DMSLAB.EXAMPLE).");
        if (string.IsNullOrWhiteSpace(samba.NetbiosDomain) || samba.NetbiosDomain.Length > 15) problems.Add("Samba:NetbiosDomain is required and at most 15 characters.");
        if (string.IsNullOrWhiteSpace(samba.BaseDn)) problems.Add("Samba:BaseDn is required.");
        if (string.IsNullOrWhiteSpace(samba.ManagedOu))
        {
            problems.Add("Samba:ManagedOu is required (the bridge only touches users inside this OU).");
        }
        else if (!string.IsNullOrWhiteSpace(samba.BaseDn) && !samba.ManagedOu.EndsWith(samba.BaseDn, StringComparison.OrdinalIgnoreCase))
        {
            problems.Add("Samba:ManagedOu must be inside Samba:BaseDn.");
        }

        if (!IsAttributeName(samba.MarkerAttribute) || samba.MarkerAttribute.Equals("unicodePwd", StringComparison.OrdinalIgnoreCase))
        {
            problems.Add("Samba:MarkerAttribute must be a valid attribute name other than unicodePwd.");
        }

        if (samba.AlignDcs.Any(string.IsNullOrWhiteSpace)) problems.Add("Samba:AlignDcs must not contain an empty host name.");
        if (samba.AlignDcTimeoutMs is < 200 or > 10000) problems.Add("Samba:AlignDcTimeoutMs must be between 200 and 10000.");
        if (!string.IsNullOrWhiteSpace(samba.PasswordPolicyGroupDn))
        {
            if (!IsDistinguishedName(samba.PasswordPolicyGroupDn)) problems.Add("Samba:PasswordPolicyGroupDn must be a distinguished name such as CN=DMS OpenLDAP Password Policy,CN=Users,DC=example,DC=org.");
            else if (!string.IsNullOrWhiteSpace(samba.BaseDn) && !samba.PasswordPolicyGroupDn.Trim().EndsWith(samba.BaseDn, StringComparison.OrdinalIgnoreCase)) problems.Add("Samba:PasswordPolicyGroupDn must be inside Samba:BaseDn.");
        }

        CheckTimeouts("Samba", samba.ConnectTimeoutMs, samba.OperationTimeoutMs, samba.PoolSize, problems);
    }

    private static void CheckTimeouts(string section, int connectMs, int operationMs, int pool, List<string> problems)
    {
        if (connectMs is < 100 or > 60000) problems.Add($"{section}:ConnectTimeoutMs must be between 100 and 60000.");
        if (operationMs is < 100 or > 120000) problems.Add($"{section}:OperationTimeoutMs must be between 100 and 120000.");
        if (pool is < 1 or > 64) problems.Add($"{section}:PoolSize must be between 1 and 64.");
    }

    /// <summary>Loose shape check: at least two <c>type=value</c> components, no control characters. The server has the final word.</summary>
    internal static bool IsDistinguishedName(string? s) =>
        !string.IsNullOrWhiteSpace(s) && !s.Any(char.IsControl)
        && System.Text.RegularExpressions.Regex.IsMatch(s.Trim(), @"^[A-Za-z][A-Za-z0-9-]*=(?:[^,\\]|\\.)+(?:,[A-Za-z][A-Za-z0-9-]*=(?:[^,\\]|\\.)+)+$");

    private static bool IsAttributeName(string? s) =>
        !string.IsNullOrWhiteSpace(s) && s.All(c => char.IsAsciiLetterOrDigit(c) || c is '-' or '.' or ';');

    private static bool IsFilter(string? s)
    {
        if (string.IsNullOrWhiteSpace(s) || s[0] != '(' || s[^1] != ')')
        {
            return false;
        }

        int depth = 0;
        foreach (char c in s)
        {
            if (c == '(') depth++;
            else if (c == ')' && --depth < 0) return false;
        }

        return depth == 0;
    }
}
