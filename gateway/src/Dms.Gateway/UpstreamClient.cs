using System.Net;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;

namespace Dms.Gateway;

public sealed class UpstreamUnavailableException(string message, Exception? inner = null) : Exception(message, inner);

/// <summary>Tracks whether the DMS server is reachable. A failure starts a cool-down during which requests go straight to the offline path.</summary>
public sealed class UpstreamHealth(TimeSpan cooldown, Func<DateTimeOffset>? clock = null)
{
    private readonly object _gate = new();
    private readonly Func<DateTimeOffset> _clock = clock ?? (() => DateTimeOffset.UtcNow);
    private DateTimeOffset _offlineUntil = DateTimeOffset.MinValue;

    public DateTimeOffset? LastOnlineAt { get; private set; }

    public DateTimeOffset? LastFailureAt { get; private set; }

    public string? LastError { get; private set; }

    public bool ShouldTry
    {
        get
        {
            lock (_gate)
            {
                return _clock() >= _offlineUntil;
            }
        }
    }

    public bool Online
    {
        get
        {
            lock (_gate)
            {
                return LastFailureAt is null || (LastOnlineAt is { } on && on > LastFailureAt);
            }
        }
    }

    public void MarkSuccess()
    {
        lock (_gate)
        {
            LastOnlineAt = _clock();
            _offlineUntil = DateTimeOffset.MinValue;
        }
    }

    public void MarkFailure(string reason)
    {
        lock (_gate)
        {
            LastFailureAt = _clock();
            LastError = reason;
            _offlineUntil = _clock() + cooldown;
        }
    }

    /// <summary>Gateway-type answers mean "the server is not there": they are treated like a connection failure.</summary>
    public static bool IsUnavailable(HttpStatusCode status) => status is HttpStatusCode.BadGateway or HttpStatusCode.ServiceUnavailable or HttpStatusCode.GatewayTimeout;
}

/// <summary>
/// Forwards requests to the DMS server. Method, path, query, headers and body go through unchanged: the device signature covers method, path and
/// query, timestamp, nonce, device id and the SHA-256 of the body, so nothing may be re-encoded. The relay never signs on behalf of a device.
/// Response compression is not undone (no automatic decompression), so response bytes are the server's bytes.
/// </summary>
public sealed class UpstreamClient : IDisposable
{
    private static readonly HashSet<string> HopByHop = new(StringComparer.OrdinalIgnoreCase)
    {
        "Connection", "Keep-Alive", "Proxy-Authenticate", "Proxy-Authorization", "TE", "Trailer", "Transfer-Encoding", "Upgrade", "Host", "Proxy-Connection",
    };

    private readonly HttpClient _http;
    private readonly Uri _origin;

    public UpstreamClient(GatewayOptions options, UpstreamHealth health, HttpMessageHandler? handler = null)
    {
        Health = health;
        if (!Uri.TryCreate(options.Upstream.Url, UriKind.Absolute, out Uri? origin))
        {
            throw new InvalidOperationException("Gateway:Upstream:Url must be an absolute URL.");
        }

        if (origin.Scheme == Uri.UriSchemeHttp && !origin.IsLoopback && !options.Upstream.AllowInsecure)
        {
            throw new InvalidOperationException("Plain HTTP to a remote upstream is refused. Use HTTPS or set Gateway:Upstream:AllowInsecure=true (lab only).");
        }

        _origin = new Uri(origin.GetLeftPart(UriPartial.Authority));
        _http = new HttpClient(handler ?? CreateHandler(options.Upstream), disposeHandler: handler is null)
        {
            Timeout = TimeSpan.FromSeconds(Math.Max(1, options.Upstream.TimeoutSeconds)),
        };
    }

    public UpstreamHealth Health { get; }

    public static bool IsHopByHop(string header) => HopByHop.Contains(header);

    public static SocketsHttpHandler CreateHandler(UpstreamOptions options)
    {
        var handler = new SocketsHttpHandler
        {
            AllowAutoRedirect = false, // a redirect would move a signed request to another origin
            AutomaticDecompression = DecompressionMethods.None,
            UseCookies = false,
            ConnectTimeout = TimeSpan.FromSeconds(10),
            PooledConnectionLifetime = TimeSpan.FromMinutes(10),
        };

        if (!string.IsNullOrWhiteSpace(options.CaPemPath))
        {
            var pins = new X509Certificate2Collection();
            pins.ImportFromPemFile(options.CaPemPath);
            handler.SslOptions.RemoteCertificateValidationCallback = (_, cert, chain, errors) =>
            {
                if (cert is null || chain is null)
                {
                    return false;
                }

                // The pin replaces the trust store, not the host name check: a certificate the same internal CA issued for
                // another host must not be accepted for the DMS server (same rule as the agent's pinned-CA validator).
                if ((errors & (System.Net.Security.SslPolicyErrors.RemoteCertificateNameMismatch | System.Net.Security.SslPolicyErrors.RemoteCertificateNotAvailable)) != 0)
                {
                    return false;
                }

                chain.ChainPolicy.TrustMode = X509ChainTrustMode.CustomRootTrust;
                chain.ChainPolicy.CustomTrustStore.Clear();
                chain.ChainPolicy.CustomTrustStore.AddRange(pins);
                chain.ChainPolicy.RevocationMode = X509RevocationMode.NoCheck;
                return chain.Build(new X509Certificate2(cert));
            };
        }

        if (!string.IsNullOrWhiteSpace(options.ClientCertPath))
        {
            var certificate = X509CertificateLoader_Load(options.ClientCertPath, options.ClientCertPassword);
            handler.SslOptions.ClientCertificates = [certificate];
        }

        return handler;
    }

    private static X509Certificate2 X509CertificateLoader_Load(string path, string? password)
        => new(path, password, X509KeyStorageFlags.EphemeralKeySet);

    /// <summary>
    /// Sends a request and returns the response with headers read (the caller disposes it). Throws <see cref="UpstreamUnavailableException"/> when the
    /// server cannot be reached; a gateway-type status (502/503/504) is returned as is and is the caller's to classify with <see cref="UpstreamHealth.IsUnavailable"/>.
    /// </summary>
    public async Task<HttpResponseMessage> SendAsync(
        string method,
        string pathAndQuery,
        IEnumerable<KeyValuePair<string, string[]>> headers,
        byte[]? body,
        CancellationToken cancellationToken,
        IEnumerable<KeyValuePair<string, string>>? extraHeaders = null)
    {
        var request = new HttpRequestMessage(new HttpMethod(method), new Uri(_origin, pathAndQuery));
        if (body is { Length: > 0 } || string.Equals(method, "POST", StringComparison.OrdinalIgnoreCase) || string.Equals(method, "PUT", StringComparison.OrdinalIgnoreCase))
        {
            request.Content = new ByteArrayContent(body ?? []);
        }

        foreach ((string name, string[] values) in headers)
        {
            if (HopByHop.Contains(name) || name.Equals("Content-Length", StringComparison.OrdinalIgnoreCase))
            {
                continue;
            }

            if (!request.Headers.TryAddWithoutValidation(name, values))
            {
                request.Content?.Headers.TryAddWithoutValidation(name, values);
            }
        }

        if (extraHeaders is not null)
        {
            foreach ((string name, string value) in extraHeaders)
            {
                request.Headers.Remove(name);
                request.Headers.TryAddWithoutValidation(name, value);
            }
        }

        try
        {
            return await _http.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, cancellationToken);
        }
        catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException or IOException && !cancellationToken.IsCancellationRequested)
        {
            throw new UpstreamUnavailableException(ex.Message, ex);
        }
    }

    public void Dispose() => _http.Dispose();
}
