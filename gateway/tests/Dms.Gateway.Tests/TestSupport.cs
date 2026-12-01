using System.Net;
using System.Security.Cryptography;
using System.Text;
using Microsoft.AspNetCore.Hosting;
using Microsoft.AspNetCore.Mvc.Testing;
using Microsoft.Extensions.DependencyInjection;
using Dms.Gateway;

namespace Dms.Gateway.Tests;

public sealed record Recorded(string Method, string PathAndQuery, Dictionary<string, string[]> Headers, byte[] Body)
{
    public string? Header(string name) => Headers.FirstOrDefault(p => p.Key.Equals(name, StringComparison.OrdinalIgnoreCase)).Value?.FirstOrDefault();
}

/// <summary>A scriptable DMS server: can be switched off (connection failure), records every request it receives.</summary>
public sealed class FakeUpstream : HttpMessageHandler
{
    private readonly object _gate = new();
    public bool Online { get; set; } = true;

    public List<Recorded> Requests { get; } = [];

    public Func<Recorded, HttpResponseMessage> Responder { get; set; } = _ => new HttpResponseMessage(HttpStatusCode.OK) { Content = new StringContent("{}", Encoding.UTF8, "application/json") };

    public List<Recorded> Seen(string pathContains)
    {
        lock (_gate)
        {
            return Requests.Where(r => r.PathAndQuery.Contains(pathContains, StringComparison.Ordinal)).ToList();
        }
    }

    protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
    {
        if (!Online)
        {
            throw new HttpRequestException("fake upstream is offline");
        }

        byte[] body = request.Content is null ? [] : await request.Content.ReadAsByteArrayAsync(cancellationToken);
        var headers = new Dictionary<string, string[]>(StringComparer.OrdinalIgnoreCase);
        foreach (var h in request.Headers)
        {
            headers[h.Key] = h.Value.ToArray();
        }

        if (request.Content is not null)
        {
            foreach (var h in request.Content.Headers)
            {
                headers[h.Key] = h.Value.ToArray();
            }
        }

        var rec = new Recorded(request.Method.Method, request.RequestUri!.PathAndQuery, headers, body);
        lock (_gate)
        {
            Requests.Add(rec);
        }

        return Responder(rec);
    }
}

public sealed class RelayFactory : WebApplicationFactory<Program>
{
    public RelayFactory(FakeUpstream upstream, Dictionary<string, string>? settings = null)
    {
        Upstream = upstream;
        StorageDir = Path.Combine(Path.GetTempPath(), "dms-gw-test-" + Guid.NewGuid().ToString("N"));
        Settings = settings ?? [];
    }

    public FakeUpstream Upstream { get; }

    public string StorageDir { get; }

    private Dictionary<string, string> Settings { get; }

    protected override void ConfigureWebHost(IWebHostBuilder builder)
    {
        builder.UseSetting("Gateway:Upstream:Url", "http://127.0.0.1:9");
        builder.UseSetting("Gateway:StoragePath", StorageDir);
        builder.UseSetting("Gateway:RunBackgroundServices", "false");
        foreach ((string key, string value) in Settings)
        {
            builder.UseSetting(key, value);
        }

        builder.ConfigureServices(services => services.AddSingleton<HttpMessageHandler>(Upstream));
    }

    public T Get<T>() where T : notnull => Services.GetRequiredService<T>();

    /// <summary>Marks the fake server reachable again for the relay (the cool-down would otherwise delay the next try).</summary>
    public void ServerBack()
    {
        Upstream.Online = true;
        Get<UpstreamHealth>().MarkSuccess();
    }

    protected override void Dispose(bool disposing)
    {
        base.Dispose(disposing);
        try
        {
            Microsoft.Data.Sqlite.SqliteConnection.ClearAllPools();
            if (Directory.Exists(StorageDir))
            {
                Directory.Delete(StorageDir, true);
            }
        }
        catch (IOException)
        {
        }
    }
}

public static class Dev
{
    public const string DeviceId = "7f1c2a56-4d3e-4a8b-9c1d-0e2f3a4b5c6d";

    public static HttpRequestMessage Signed(string path, string body, string nonce, long? timestamp = null, string deviceId = DeviceId, HttpMethod? method = null)
    {
        var request = new HttpRequestMessage(method ?? HttpMethod.Post, path)
        {
            Content = new ByteArrayContent(Encoding.UTF8.GetBytes(body)),
        };
        request.Content.Headers.ContentType = new("application/json") { CharSet = "utf-8" };
        request.Headers.TryAddWithoutValidation("X-DMS-Device-Id", deviceId);
        request.Headers.TryAddWithoutValidation("X-DMS-Timestamp", (timestamp ?? DateTimeOffset.UtcNow.ToUnixTimeSeconds()).ToString());
        request.Headers.TryAddWithoutValidation("X-DMS-Nonce", nonce);
        request.Headers.TryAddWithoutValidation("X-DMS-Signature", Convert.ToBase64String(SHA256.HashData(Encoding.UTF8.GetBytes(nonce + body))));
        return request;
    }

    public static string Command(string commandId, long sequence, DateTimeOffset expires, string deviceId = DeviceId)
        => $"{{\"envelope\":{{\"schema\":\"dms.command.v1\",\"command_id\":\"{commandId}\",\"device_id\":\"{deviceId}\",\"sequence\":{sequence},\"nonce\":\"n{sequence}\",\"issued_at\":\"{DateTimeOffset.UtcNow:O}\",\"expires_at\":\"{expires:O}\",\"type\":\"noop\",\"payload\":{{}},\"payload_sha256\":\"x\"}},\"signature\":{{\"kid\":\"k1\",\"alg\":\"Ed25519\",\"sig\":\"AAAA\"}}}}";

    public static HttpResponseMessage Json(string json, HttpStatusCode status = HttpStatusCode.OK)
        => new(status) { Content = new StringContent(json, Encoding.UTF8, "application/json") };
}
