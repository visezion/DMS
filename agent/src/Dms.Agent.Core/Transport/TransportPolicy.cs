namespace Dms.Agent.Core.Transport;

/// <summary>How the agent reaches the server.</summary>
public enum TransportSecurityLevel
{
    /// <summary>No API address is configured (the old silent fallback to http://localhost is gone): the agent does not talk.</summary>
    NotConfigured,

    /// <summary>Plain HTTP to a remote host without the explicit lab override: refused.</summary>
    InsecureRefused,

    /// <summary>HTTPS with the operating system trust store.</summary>
    Https,

    /// <summary>HTTPS, server certificate pinned to the DMS internal CA.</summary>
    HttpsCaPinned,

    /// <summary>Plain HTTP to this computer itself (the traffic never leaves it).</summary>
    HttpLoopback,

    /// <summary>Plain HTTP to a remote host because an administrator set the lab override (logged at every start and reported in every check-in).</summary>
    HttpLabOverride,
}

public sealed record TransportDecision(bool Allowed, TransportSecurityLevel Level, string Reason)
{
    public string Label => Level switch
    {
        TransportSecurityLevel.Https => "https",
        TransportSecurityLevel.HttpsCaPinned => "https_ca_pinned",
        TransportSecurityLevel.HttpLoopback => "http_loopback",
        TransportSecurityLevel.HttpLabOverride => "http_lab_override",
        TransportSecurityLevel.InsecureRefused => "http_refused",
        _ => "not_configured",
    };
}

/// <summary>HTTPS is required. The only exceptions are this computer itself and an explicit lab override.</summary>
public static class TransportPolicy
{
    public const string LabOverrideVariable = "DMS_ALLOW_INSECURE_HTTP";

    public static TransportDecision Evaluate(string apiBaseUrl, string apiBaseUrlSource, bool labOverride, bool caPinned)
    {
        if (string.Equals(apiBaseUrlSource, "fallback", StringComparison.Ordinal) || !Uri.TryCreate(apiBaseUrl, UriKind.Absolute, out Uri? uri))
        {
            return new TransportDecision(false, TransportSecurityLevel.NotConfigured,
                "No valid DMS API address is configured (DMS_API_BASE_URL, api-base-url.txt or appsettings Dms:ApiBaseUrl).");
        }

        if (string.Equals(uri.Scheme, Uri.UriSchemeHttps, StringComparison.OrdinalIgnoreCase))
        {
            return caPinned
                ? new TransportDecision(true, TransportSecurityLevel.HttpsCaPinned, "HTTPS with the pinned internal CA.")
                : new TransportDecision(true, TransportSecurityLevel.Https, "HTTPS with the operating system trust store.");
        }

        if (!string.Equals(uri.Scheme, Uri.UriSchemeHttp, StringComparison.OrdinalIgnoreCase))
        {
            return new TransportDecision(false, TransportSecurityLevel.InsecureRefused, $"Unsupported URL scheme '{uri.Scheme}'.");
        }

        if (uri.IsLoopback)
        {
            return new TransportDecision(true, TransportSecurityLevel.HttpLoopback, "Plain HTTP to this computer.");
        }

        return labOverride
            ? new TransportDecision(true, TransportSecurityLevel.HttpLabOverride,
                $"LAB OVERRIDE: plain HTTP to {uri.Host}; commands and tokens are exposed to the network. Do not use in production.")
            : new TransportDecision(false, TransportSecurityLevel.InsecureRefused,
                $"Plain HTTP to {uri.Host} is refused. Use HTTPS (pin the internal CA) or, for a lab only, set {LabOverrideVariable}=true.");
    }

    /// <summary>The lab override: only the word <c>true</c> (any case) in the environment or in appsettings (<c>Dms:AllowInsecureHttp</c>).</summary>
    public static bool ReadLabOverride(Func<string, string?> environment, bool? appSetting) =>
        string.Equals(environment(LabOverrideVariable), "true", StringComparison.OrdinalIgnoreCase) || appSetting == true;
}
