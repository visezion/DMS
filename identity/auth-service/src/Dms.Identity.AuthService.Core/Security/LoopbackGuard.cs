using System.Net;

namespace Dms.Identity.AuthService.Security;

/// <summary>
/// The service receives its configuration, secrets included, only from the backend on this same host. This guard decides whether a
/// URL really points at the local machine, so a mistyped or malicious setting can never make the service send its token to,
/// or accept secrets from, another machine.
/// </summary>
public static class LoopbackGuard
{
    /// <summary>True when the host is <c>localhost</c> or a loopback IP address (127.0.0.0/8, ::1). Names that merely resolve to loopback are refused on purpose.</summary>
    public static bool IsLoopback(Uri uri)
    {
        if (!uri.IsAbsoluteUri)
        {
            return false;
        }

        string host = uri.Host.Trim('[', ']');
        if (host.Equals("localhost", StringComparison.OrdinalIgnoreCase))
        {
            return true;
        }

        return IPAddress.TryParse(host, out var ip) && IPAddress.IsLoopback(ip);
    }

    /// <summary>Returns the parsed URL or throws <see cref="InvalidOperationException"/> when it is not a loopback http(s) URL.</summary>
    public static Uri Require(string url)
    {
        if (!Uri.TryCreate(url, UriKind.Absolute, out var uri)
            || (uri.Scheme != Uri.UriSchemeHttp && uri.Scheme != Uri.UriSchemeHttps)
            || !IsLoopback(uri))
        {
            throw new InvalidOperationException("The backend URL must be a loopback address (127.0.0.1, ::1 or localhost); refusing to use it.");
        }

        return uri;
    }
}
