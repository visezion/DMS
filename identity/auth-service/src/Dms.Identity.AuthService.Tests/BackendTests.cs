using System.Net;
using System.Text;
using Dms.Identity.AuthService.Backend;
using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Logon;
using Dms.Identity.AuthService.Tests.Support;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.AuthService.Tests;

public sealed class BackendTests
{
    private static LogonEvent Ev(int n) => new() { RequestId = "r" + n, Username = "u" + n, Result = "in_sync", Op = "logon" };

    private sealed class FakeBackend : IBackendApi
    {
        public int FailEventPosts { get; set; }
        public List<IReadOnlyList<LogonEvent>> Delivered { get; } = new();
        public int EventCalls { get; private set; }
        public List<string?> EtagsSeen { get; } = new();
        public Queue<ConfigFetchResult> ConfigResults { get; } = new();

        public Task<ConfigFetchResult> GetConfigAsync(string? etag, CancellationToken ct)
        {
            EtagsSeen.Add(etag);
            return Task.FromResult(ConfigResults.Count > 0 ? ConfigResults.Dequeue() : new ConfigFetchResult(ConfigFetchStatus.NotModified));
        }

        public Task<bool> PostEventsAsync(IReadOnlyList<LogonEvent> events, CancellationToken ct)
        {
            EventCalls++;
            if (FailEventPosts > 0) { FailEventPosts--; return Task.FromResult(false); }
            Delivered.Add(events);
            return Task.FromResult(true);
        }

        public Task<bool> PostHealthAsync(HealthReport report, CancellationToken ct) => Task.FromResult(true);
    }

    [Fact]
    public void Queue_drops_the_oldest_event_when_full()
    {
        var q = new EventQueue(3);
        for (int i = 1; i <= 5; i++) q.Enqueue(Ev(i));

        Assert.Equal(3, q.Count);
        Assert.Equal(2, q.Dropped);
        Assert.Equal(new[] { "r3", "r4", "r5" }, q.TakeBatch(10).Select(e => e.RequestId));
    }

    [Fact]
    public void Requeued_batch_goes_back_to_the_front_in_order_and_overflow_drops_the_oldest()
    {
        var q = new EventQueue(4);
        for (int i = 1; i <= 4; i++) q.Enqueue(Ev(i));
        var batch = q.TakeBatch(2); // r1, r2
        q.Enqueue(Ev(5));
        q.Enqueue(Ev(6)); // queue: r3 r4 r5 r6 (full)
        q.Requeue(batch); // r1 r2 r3 r4 r5 r6 -> oldest two dropped

        Assert.Equal(new[] { "r3", "r4", "r5", "r6" }, q.TakeBatch(10).Select(e => e.RequestId));
        Assert.Equal(2, q.Dropped);
    }

    [Fact]
    public async Task Enqueue_never_blocks_even_with_no_backend()
    {
        var q = new EventQueue(10);
        var sw = System.Diagnostics.Stopwatch.StartNew();
        await Task.WhenAll(Enumerable.Range(0, 50).Select(i => Task.Run(() => q.Enqueue(Ev(i)))));
        Assert.True(sw.Elapsed < TimeSpan.FromSeconds(2));
        Assert.Equal(10, q.Count);
    }

    [Fact]
    public async Task Shipper_retries_with_backoff_and_delivers_each_event_once_in_order()
    {
        var q = new EventQueue(100);
        for (int i = 1; i <= 5; i++) q.Enqueue(Ev(i));
        var backend = new FakeBackend { FailEventPosts = 2 };
        var delays = new List<TimeSpan>();
        using var cts = new CancellationTokenSource();
        var shipper = new EventShipper(q, backend, new BackendOptions { EventBatchSize = 2, EventFlushSeconds = 5 }, new ListLogger<EventShipper>(new()),
            (d, ct) => { delays.Add(d); if (backend.Delivered.Count >= 3) cts.Cancel(); return Task.CompletedTask; });

        await shipper.RunAsync(cts.Token);

        Assert.Equal(new[] { "r1", "r2", "r3", "r4", "r5" }, backend.Delivered.SelectMany(b => b).Select(e => e.RequestId));
        Assert.Equal(3, backend.Delivered.Count); // batches of 2, 2, 1
        Assert.True(delays[0] >= TimeSpan.FromSeconds(2) && delays[1] > delays[0]); // back-off grew after two failures
        Assert.Equal(0, q.Count);
    }

    [Fact]
    public async Task Failed_delivery_keeps_the_events_queued()
    {
        var q = new EventQueue(100);
        q.Enqueue(Ev(1));
        var backend = new FakeBackend { FailEventPosts = 1 };
        var shipper = new EventShipper(q, backend, new BackendOptions(), new ListLogger<EventShipper>(new()));

        Assert.False(await shipper.FlushOnceAsync(CancellationToken.None));
        Assert.Equal(1, q.Count);
        Assert.True(await shipper.FlushOnceAsync(CancellationToken.None));
        Assert.Equal(0, q.Count);
    }

    [Fact]
    public async Task Config_poller_sends_the_ETag_applies_changes_and_keeps_old_settings_when_the_new_ones_are_invalid()
    {
        var h = new Harness();
        var backend = new FakeBackend();
        var poller = new ConfigPoller(backend, h.Settings, new BackendOptions(), new ListLogger<ConfigPoller>(h.Logs));

        backend.ConfigResults.Enqueue(new ConfigFetchResult(ConfigFetchStatus.Changed,
            new RemoteConfig { Samba = new RemoteConfig.RemoteSamba { ManagedOu = "OU=Other,DC=lab,DC=test" }, RevokedSerials = new() { "ab" } }, "\"v1\""));
        Assert.True(await poller.PollOnceAsync(CancellationToken.None));
        Assert.Equal("OU=Other,DC=lab,DC=test", h.Settings.Current.Samba.ManagedOu);

        await poller.PollOnceAsync(CancellationToken.None); // 304
        Assert.Equal(new string?[] { null, "\"v1\"" }, backend.EtagsSeen);

        backend.ConfigResults.Enqueue(new ConfigFetchResult(ConfigFetchStatus.Changed,
            new RemoteConfig { Samba = new RemoteConfig.RemoteSamba { ManagedOu = "OU=Elsewhere,DC=other,DC=net" } }, "\"v2\""));
        await poller.PollOnceAsync(CancellationToken.None);
        Assert.Equal("OU=Other,DC=lab,DC=test", h.Settings.Current.Samba.ManagedOu); // rejected: outside the base DN
        await poller.PollOnceAsync(CancellationToken.None);
        Assert.Equal("\"v1\"", backend.EtagsSeen[^1]); // the rejected config's ETag was not remembered
    }

    [Fact]
    public void Secrets_delivered_by_the_backend_are_used_but_never_logged()
    {
        var h = new Harness(o => { o.OpenLdap.SearchPassword = ""; o.Samba.ResetPassword = ""; });
        Assert.False(h.Settings.Current.Configured); // secrets missing -> not usable yet

        bool applied = h.Settings.Apply(new RemoteConfig
        {
            OpenLdap = new RemoteConfig.RemoteOpenLdap { SearchDn = "cn=s,dc=lab,dc=test", SearchPassword = Secrets.SearchPassword },
            Samba = new RemoteConfig.RemoteSamba { ResetDn = "cn=r,dc=lab,dc=test", ResetPassword = Secrets.ResetPassword },
        });

        Assert.True(applied);
        Assert.True(h.Settings.Current.Configured);
        Assert.Equal(Secrets.SearchPassword, h.Settings.Current.OpenLdap.SearchPassword);
        Assert.DoesNotContain(Secrets.SearchPassword, h.AllLogs);
        Assert.DoesNotContain(Secrets.ResetPassword, h.AllLogs);
    }

    [Fact]
    public void Invalid_backend_settings_are_logged_without_secret_values()
    {
        var h = new Harness();
        h.Settings.Apply(new RemoteConfig { Samba = new RemoteConfig.RemoteSamba { ResetPassword = "" , Realm = "" }, OpenLdap = new RemoteConfig.RemoteOpenLdap { SearchPassword = Secrets.SearchPassword, BaseDn = "" } });
        Assert.DoesNotContain(Secrets.SearchPassword, h.AllLogs);
        Assert.DoesNotContain(Secrets.ResetPassword, h.AllLogs);
        Assert.Contains("invalid", h.AllLogs);
    }

    [Fact]
    public void Parse_accepts_the_config_with_or_without_a_data_wrapper()
    {
        const string inner = "{\"bridge_id\":\"b1\",\"samba\":{\"realm\":\"X.Y\"},\"revoked_serials\":[\"0A\"]}";
        Assert.Equal("X.Y", BackendClient.ParseConfig(inner)!.Samba!.Realm);
        Assert.Equal("b1", BackendClient.ParseConfig("{\"data\":" + inner + "}")!.BridgeId);
    }

    // ---- loopback-only channel ----

    [Theory]
    [InlineData("http://10.0.0.5:8000")]
    [InlineData("https://dms.example.com")]
    [InlineData("http://192.168.1.10")]
    [InlineData("http://127.0.0.1.evil.example")]
    [InlineData("file:///etc/passwd")]
    public void Non_loopback_backend_addresses_are_refused(string url)
    {
        Assert.Throws<InvalidOperationException>(() => BackendClient.CreateHttpClient(new BackendOptions { BaseUrl = url }));
        var problems = OptionsValidator.Validate(new AuthServiceOptions { Backend = { BaseUrl = url, TokenFile = "t" } });
        Assert.Contains(problems, p => p.Contains("loopback"));
    }

    [Theory]
    [InlineData("http://127.0.0.1:8000")]
    [InlineData("http://localhost:8000")]
    [InlineData("http://[::1]:8000")]
    public void Loopback_addresses_are_accepted(string url)
    {
        using var http = BackendClient.CreateHttpClient(new BackendOptions { BaseUrl = url });
        var client = new BackendClient(http, new FixedToken("t"), new ListLogger<BackendClient>(new()));
        Assert.NotNull(client);
    }

    [Fact]
    public void Backend_client_constructor_itself_refuses_a_non_loopback_http_client()
    {
        using var http = new HttpClient { BaseAddress = new Uri("http://10.1.2.3/") };
        Assert.Throws<InvalidOperationException>(() => new BackendClient(http, new FixedToken("t"), new ListLogger<BackendClient>(new())));
    }

    [Fact]
    public async Task Client_sends_the_bearer_token_and_ETag_to_the_config_endpoint()
    {
        var handler = new StubHandler(_ => new HttpResponseMessage(HttpStatusCode.NotModified));
        using var http = BackendClient.CreateHttpClient(new BackendOptions { BaseUrl = "http://127.0.0.1:8000" }, handler);
        var client = new BackendClient(http, new FixedToken("tok-123"), new ListLogger<BackendClient>(new()));

        var result = await client.GetConfigAsync("\"abc\"", CancellationToken.None);

        Assert.Equal(ConfigFetchStatus.NotModified, result.Status);
        var request = Assert.Single(handler.Requests);
        Assert.Equal("/api/v1/identity/service/config", request.RequestUri!.AbsolutePath);
        Assert.Equal("Bearer tok-123", request.Headers.Authorization!.ToString());
        Assert.Equal("\"abc\"", request.Headers.GetValues("If-None-Match").Single());
    }

    [Fact]
    public async Task Client_sends_nothing_while_the_token_file_is_missing()
    {
        var handler = new StubHandler(_ => new HttpResponseMessage(HttpStatusCode.OK));
        using var http = BackendClient.CreateHttpClient(new BackendOptions { BaseUrl = "http://127.0.0.1:8000" }, handler);
        var client = new BackendClient(http, new FixedToken(null), new ListLogger<BackendClient>(new()));

        Assert.Equal(ConfigFetchStatus.Failed, (await client.GetConfigAsync(null, CancellationToken.None)).Status);
        Assert.False(await client.PostEventsAsync(new[] { Ev(1) }, CancellationToken.None));
        Assert.Empty(handler.Requests);
    }

    [Fact]
    public async Task Config_response_body_is_never_logged()
    {
        var logs = new System.Collections.Concurrent.ConcurrentQueue<string>();
        var body = "{\"openldap\":{\"search_password\":\"" + Secrets.SearchPassword + "\"}}";
        var handler = new StubHandler(_ => new HttpResponseMessage(HttpStatusCode.OK) { Content = new StringContent(body, Encoding.UTF8, "application/json") });
        using var http = BackendClient.CreateHttpClient(new BackendOptions { BaseUrl = "http://127.0.0.1:8000" }, handler);
        var client = new BackendClient(http, new FixedToken("t"), new ListLogger<BackendClient>(logs));

        var result = await client.GetConfigAsync(null, CancellationToken.None);

        Assert.Equal(Secrets.SearchPassword, result.Config!.OpenLdap!.SearchPassword);
        Assert.DoesNotContain(Secrets.SearchPassword, string.Join("\n", logs));
    }

    [Fact]
    public void Token_file_is_read_trimmed_and_missing_file_gives_null()
    {
        string path = Path.GetTempFileName();
        try
        {
            File.WriteAllText(path, "  secret-token\r\n");
            Assert.Equal("secret-token", new FileServiceTokenProvider(path).GetToken());
        }
        finally { File.Delete(path); }

        Assert.Null(new FileServiceTokenProvider(Path.Combine(Path.GetTempPath(), "no-such-token-file")).GetToken());
    }

    private sealed class FixedToken(string? token) : IServiceTokenProvider
    {
        public string? GetToken() => token;
    }

    private sealed class StubHandler(Func<HttpRequestMessage, HttpResponseMessage> respond) : HttpMessageHandler
    {
        public List<HttpRequestMessage> Requests { get; } = new();

        protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
        {
            Requests.Add(request);
            return Task.FromResult(respond(request));
        }
    }
}
