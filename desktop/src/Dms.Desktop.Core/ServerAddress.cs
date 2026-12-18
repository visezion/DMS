using System.Text.RegularExpressions;

namespace Dms.Desktop.Core;

public enum ServerAddressError
{
    None,
    Empty,
    NotHttp,
    Malformed,
    NoHost,
    HasCredentials,
}

/// <summary>Validates the DMS server address a user types and reduces it to an origin.</summary>
public static class ServerAddress
{
    private static readonly Regex SchemePrefix = new("^https?://", RegexOptions.IgnoreCase | RegexOptions.CultureInvariant);

    /// <summary>
    /// Accepts only http or https addresses with a host and no user info. A path, query or fragment is dropped,
    /// so the result is always an origin such as "https://host" or "http://host:8080" (no trailing slash).
    /// </summary>
    public static bool TryNormalize(string? input, out string origin, out ServerAddressError error)
    {
        origin = string.Empty;
        var text = input?.Trim() ?? string.Empty;
        if (text.Length == 0)
        {
            error = ServerAddressError.Empty;
            return false;
        }

        if (!SchemePrefix.IsMatch(text))
        {
            error = ServerAddressError.NotHttp;
            return false;
        }

        if (text.Any(char.IsControl) || text.Any(char.IsWhiteSpace))
        {
            error = ServerAddressError.Malformed;
            return false;
        }

        if (!Uri.TryCreate(text, UriKind.Absolute, out var uri))
        {
            error = ServerAddressError.Malformed;
            return false;
        }

        if (uri.Scheme != Uri.UriSchemeHttp && uri.Scheme != Uri.UriSchemeHttps)
        {
            error = ServerAddressError.NotHttp;
            return false;
        }

        if (!string.IsNullOrEmpty(uri.UserInfo) || AuthorityHasAt(text))
        {
            error = ServerAddressError.HasCredentials;
            return false;
        }

        if (string.IsNullOrEmpty(uri.Host))
        {
            error = ServerAddressError.NoHost;
            return false;
        }

        origin = uri.GetLeftPart(UriPartial.Authority).TrimEnd('/').ToLowerInvariant();
        error = ServerAddressError.None;
        return true;
    }

    /// <summary>Convenience wrapper that returns null when the address is not valid.</summary>
    public static string? NormalizeOrNull(string? input) =>
        TryNormalize(input, out var origin, out _) ? origin : null;

    // "http://user@host" or "http://host@evil" keep an '@' in the authority part.
    private static bool AuthorityHasAt(string text)
    {
        var start = text.IndexOf("://", StringComparison.Ordinal) + 3;
        var end = text.IndexOfAny(new[] { '/', '?', '#' }, start);
        var authority = end < 0 ? text[start..] : text[start..end];
        return authority.Contains('@');
    }
}
