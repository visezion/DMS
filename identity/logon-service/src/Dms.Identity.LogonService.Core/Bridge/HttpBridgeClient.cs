using System.Buffers;
using System.Net;
using System.Net.Http;
using System.Net.Security;
using System.Security.Authentication;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text.Json;
using Dms.Identity.LogonService.Config;

namespace Dms.Identity.LogonService.Bridge;

/// <summary>
/// HTTPS client of one bridge (contract section 3): TLS 1.2+, pinned CA, hostname check, device certificate as client certificate, bounded timeout,
/// no redirects. The password is written straight from the request's char array into a fixed byte buffer that is zeroed afterwards.
/// (The TLS stack keeps its own transient copies; that cannot be controlled from managed code.)
/// </summary>
public sealed class HttpBridgeClient : IBridgeClient, IDisposable
{
    private const int MaxResponseBytes = 64 * 1024;
    private const int BodyBufferBytes = 48 * 1024; // 2 passwords x 1024 chars x up to 6 JSON bytes each + fields

    private readonly ILogonConfigProvider _config;
    private readonly IDeviceIdentityProvider _device;
    private readonly Func<HttpMessageHandler>? _handlerFactory;
    private readonly object _gate = new();
    private string? _clientKey;
    private HttpClient? _client;

    /// <param name="handlerFactory">Test seam: replaces the real handler (and with it TLS and client certificate selection).</param>
    public HttpBridgeClient(ILogonConfigProvider config, IDeviceIdentityProvider device, Func<HttpMessageHandler>? handlerFactory = null)
    {
        _config = config;
        _device = device;
        _handlerFactory = handlerFactory;
    }

    public async Task<BridgeReply> VerifyAsync(Uri bridge, BridgeRequest request, TimeSpan timeout, CancellationToken cancellationToken)
    {
        if (bridge.Scheme != Uri.UriSchemeHttps && _handlerFactory is null)
        {
            throw new BridgeTransportException("bridge_url_not_https");
        }

        HttpClient client;
        try
        {
            client = GetClient();
        }
        catch (Exception ex) when (ex is CryptographicException or ArgumentException)
        {
            // The pinned CA text is not usable: no connection is made (the OS trust store is never a fallback).
            throw new BridgeTransportException("tls_failure");
        }

        byte[] buffer = new byte[BodyBufferBytes];
        try
        {
            int length = WriteBody(buffer, request);
            using var message = new HttpRequestMessage(HttpMethod.Post, new Uri(WithTrailingSlash(bridge), "v1/logon/verify"));
            message.Version = HttpVersion.Version11;
            message.Headers.Accept.ParseAdd("application/json");
            message.Content = new ByteArrayContent(buffer, 0, length);
            message.Content.Headers.ContentType = new System.Net.Http.Headers.MediaTypeHeaderValue("application/json");

            long started = System.Diagnostics.Stopwatch.GetTimestamp();
            using var cts = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
            cts.CancelAfter(timeout);
            try
            {
                using HttpResponseMessage response = await client.SendAsync(message, HttpCompletionOption.ResponseHeadersRead, cts.Token).ConfigureAwait(false);
                byte[] body = await ReadLimitedAsync(response, cts.Token).ConfigureAwait(false);
                long elapsed = (long)System.Diagnostics.Stopwatch.GetElapsedTime(started).TotalMilliseconds;
                return Parse(response.StatusCode, body, elapsed);
            }
            catch (OperationCanceledException) when (!cancellationToken.IsCancellationRequested)
            {
                throw new BridgeTransportException("timeout");
            }
            catch (HttpRequestException ex)
            {
                // The exception message is not propagated: it can name internal hosts. Only the type of failure is kept.
                throw new BridgeTransportException(ex.InnerException is AuthenticationException ? "tls_failure" : "connect_failure");
            }
            catch (IOException)
            {
                throw new BridgeTransportException("io_failure");
            }
        }
        finally
        {
            CryptographicOperations.ZeroMemory(buffer);
        }
    }

    public void Dispose()
    {
        lock (_gate)
        {
            _client?.Dispose();
            _client = null;
        }
    }

    internal static BridgeReply Parse(HttpStatusCode httpStatus, ReadOnlySpan<byte> body, long elapsedMs)
    {
        string? status = null;
        string? sam = null;
        string? netbios = null;
        string? realm = null;
        try
        {
            using JsonDocument document = JsonDocument.Parse(body.ToArray(), new JsonDocumentOptions { MaxDepth = 8 });
            JsonElement root = document.RootElement;
            if (root.ValueKind == JsonValueKind.Object)
            {
                status = Str(root, "status");
                sam = Str(root, "sam_account_name");
                netbios = Str(root, "netbios_domain");
                realm = Str(root, "realm");
            }
        }
        catch (JsonException)
        {
            // handled below as an unreadable answer
        }

        if (status is not null && BridgeReply.KnownStatuses.Contains(status))
        {
            // A JSON verdict is honoured even with 4xx (for example 429 with status "denied"); a 5xx is a bridge fault unless it says "unavailable".
            if ((int)httpStatus < 500 || status == "unavailable")
            {
                return new BridgeReply(status, sam, netbios, realm, elapsedMs);
            }
        }

        throw new BridgeTransportException((int)httpStatus >= 500 ? "bridge_error" : "bad_response");
    }

    private static string? Str(JsonElement root, string name) =>
        root.TryGetProperty(name, out JsonElement value) && value.ValueKind == JsonValueKind.String ? value.GetString() : null;

    private static async Task<byte[]> ReadLimitedAsync(HttpResponseMessage response, CancellationToken cancellationToken)
    {
        long? declared = response.Content.Headers.ContentLength;
        if (declared > MaxResponseBytes)
        {
            throw new BridgeTransportException("response_too_large");
        }

        await using Stream stream = await response.Content.ReadAsStreamAsync(cancellationToken).ConfigureAwait(false);
        using var memory = new MemoryStream();
        byte[] chunk = new byte[4096];
        int read;
        while ((read = await stream.ReadAsync(chunk, cancellationToken).ConfigureAwait(false)) > 0)
        {
            memory.Write(chunk, 0, read);
            if (memory.Length > MaxResponseBytes)
            {
                throw new BridgeTransportException("response_too_large");
            }
        }

        return memory.ToArray();
    }

    /// <summary>Builds the contract section 3 JSON into <paramref name="buffer"/> and returns its length.</summary>
    internal static int WriteBody(byte[] buffer, BridgeRequest request)
    {
        var sink = new FixedBufferWriter(buffer);
        using (var writer = new Utf8JsonWriter(sink))
        {
            writer.WriteStartObject();
            writer.WriteString("request_id", request.Logon.RequestId);
            writer.WriteString("op", request.Logon.Op);
            writer.WriteString("username", request.Logon.Username);
            writer.WriteString("password", request.Logon.Password);
            if (request.Logon.NewPassword.Length > 0)
            {
                writer.WriteString("new_password", request.Logon.NewPassword);
            }

            writer.WriteString("device_id", request.DeviceId);
            writer.WriteString("computer", request.Computer);
            writer.WriteEndObject();
        }

        return sink.Written;
    }

    private static Uri WithTrailingSlash(Uri uri) =>
        uri.AbsoluteUri.EndsWith('/') ? uri : new Uri(uri.AbsoluteUri + "/");

    private HttpClient GetClient()
    {
        LogonServiceConfig config = _config.Current;
        string key = config.BridgeCaPem;
        lock (_gate)
        {
            if (_client is not null && _clientKey == key)
            {
                return _client;
            }

            _client?.Dispose();
            _client = new HttpClient(_handlerFactory?.Invoke() ?? CreateHandler(key), disposeHandler: true) { Timeout = Timeout.InfiniteTimeSpan };
            _clientKey = key;
            return _client;
        }
    }

    private SocketsHttpHandler CreateHandler(string caPem)
    {
        // No usable pin means no connection: the operating system trust store is never a fallback for the bridge.
        X509Certificate2Collection pins = PinnedCaValidator.ParsePins(caPem);
        var handler = new SocketsHttpHandler
        {
            AllowAutoRedirect = false,
            UseCookies = false,
            UseProxy = false,
            ConnectTimeout = TimeSpan.FromSeconds(3),
            PooledConnectionLifetime = TimeSpan.FromMinutes(5),
            PooledConnectionIdleTimeout = TimeSpan.FromMinutes(1),
        };
        handler.SslOptions.EnabledSslProtocols = SslProtocols.Tls12 | SslProtocols.Tls13;
        handler.SslOptions.CertificateRevocationCheckMode = X509RevocationMode.NoCheck;
        handler.SslOptions.RemoteCertificateValidationCallback = (_, certificate, chain, errors) =>
            PinnedCaValidator.Validate(certificate as X509Certificate2, chain, errors, pins);
        handler.SslOptions.LocalCertificateSelectionCallback = SelectClientCertificate;
        return handler;
    }

    private X509Certificate SelectClientCertificate(object sender, string targetHost, X509CertificateCollection localCertificates, X509Certificate? remoteCertificate, string[] acceptableIssuers)
    {
        try
        {
            return _device.Get()?.Certificate!; // null = send no client certificate
        }
        catch (CryptographicException)
        {
            return null!;
        }
    }

    /// <summary>An <see cref="IBufferWriter{T}"/> over one fixed array, so no intermediate copy of the password is left behind by buffer growth.</summary>
    private sealed class FixedBufferWriter(byte[] buffer) : IBufferWriter<byte>
    {
        public int Written { get; private set; }

        public void Advance(int count) => Written += count;

        public Memory<byte> GetMemory(int sizeHint = 0) => Fit(sizeHint) ? buffer.AsMemory(Written) : throw new BridgeTransportException("request_too_large");

        public Span<byte> GetSpan(int sizeHint = 0) => Fit(sizeHint) ? buffer.AsSpan(Written) : throw new BridgeTransportException("request_too_large");

        private bool Fit(int sizeHint) => buffer.Length - Written >= Math.Max(sizeHint, 1);
    }
}
