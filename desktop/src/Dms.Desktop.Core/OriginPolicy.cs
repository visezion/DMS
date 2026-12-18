namespace Dms.Desktop.Core;

/// <summary>Decides whether a URL is shown inside the app, sent to the default browser, or refused.</summary>
public enum NavigationDecision
{
    /// <summary>Same origin as the configured server (or the app's own offline page): stay in the app.</summary>
    InApp,

    /// <summary>Another http or https origin: hand to the default browser.</summary>
    ExternalBrowser,

    /// <summary>Anything else (javascript:, file:, ftp: ...): do nothing.</summary>
    Block,
}

public static class OriginPolicy
{
    public static bool IsHttpUrl(string? url, out Uri uri)
    {
        uri = null!;
        if (string.IsNullOrWhiteSpace(url) || !Uri.TryCreate(url, UriKind.Absolute, out var parsed))
        {
            return false;
        }

        if (parsed.Scheme != Uri.UriSchemeHttp && parsed.Scheme != Uri.UriSchemeHttps)
        {
            return false;
        }

        uri = parsed;
        return !string.IsNullOrEmpty(parsed.Host);
    }

    /// <summary>True when the URL has the same scheme, host and port as the server origin.</summary>
    public static bool IsSameOrigin(string? serverOrigin, string? url)
    {
        if (!IsHttpUrl(serverOrigin, out var server) || !IsHttpUrl(url, out var target))
        {
            return false;
        }

        return string.Equals(server.Scheme, target.Scheme, StringComparison.OrdinalIgnoreCase)
            && string.Equals(server.Host, target.Host, StringComparison.OrdinalIgnoreCase)
            && server.Port == target.Port;
    }

    /// <summary>
    /// Chooses what to do with a navigation target. The data: and about:blank URLs are the app's own local pages
    /// (WebView2 loads NavigateToString content through a data URL), so they stay in the app.
    /// </summary>
    public static NavigationDecision Decide(string? serverOrigin, string? url)
    {
        if (string.IsNullOrWhiteSpace(url))
        {
            return NavigationDecision.Block;
        }

        if (url.StartsWith("data:text/html", StringComparison.OrdinalIgnoreCase)
            || string.Equals(url, "about:blank", StringComparison.OrdinalIgnoreCase))
        {
            return NavigationDecision.InApp;
        }

        if (!IsHttpUrl(url, out _))
        {
            return NavigationDecision.Block;
        }

        return IsSameOrigin(serverOrigin, url) ? NavigationDecision.InApp : NavigationDecision.ExternalBrowser;
    }
}
