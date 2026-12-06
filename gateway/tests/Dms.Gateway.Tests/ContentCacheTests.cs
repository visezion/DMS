using System.Net;
using System.Security.Cryptography;
using System.Text;
using Dms.Gateway;
using Xunit;

namespace Dms.Gateway.Tests;

public class ContentCacheUnitTests : IDisposable
{
    private readonly string _dir = Path.Combine(Path.GetTempPath(), "dms-gw-cache-" + Guid.NewGuid().ToString("N"));

    public void Dispose()
    {
        if (Directory.Exists(_dir))
        {
            Directory.Delete(_dir, true);
        }
    }

    private static string Sha(byte[] data) => Convert.ToHexString(SHA256.HashData(data)).ToLowerInvariant();

    [Fact]
    public async Task Fill_stores_only_when_the_hash_matches()
    {
        var cache = new ContentCache(_dir, 1000, 1000);
        byte[] data = Encoding.UTF8.GetBytes("package-bytes");

        Assert.Equal(CacheFillOutcome.HashMismatch, await cache.FillAsync(Sha(Encoding.UTF8.GetBytes("other")), new MemoryStream(data), default));
        Assert.Equal(0, cache.Count);
        Assert.Empty(Directory.EnumerateFiles(_dir, ".tmp-*", SearchOption.AllDirectories));

        Assert.Equal(CacheFillOutcome.Stored, await cache.FillAsync(Sha(data), new MemoryStream(data), default));
        await using FileStream hit = cache.TryOpen(Sha(data))!;
        Assert.Equal(data.Length, hit.Length);
    }

    [Fact]
    public async Task Objects_over_the_object_limit_are_refused()
    {
        var cache = new ContentCache(_dir, 1000, 10);
        byte[] data = new byte[50];
        Assert.Equal(CacheFillOutcome.TooLarge, await cache.FillAsync(Sha(data), new MemoryStream(data), default));
        Assert.Equal(0, cache.Count);
    }

    [Fact]
    public async Task Least_recently_used_object_is_evicted_first()
    {
        DateTime now = new(2030, 1, 1, 0, 0, 0, DateTimeKind.Utc);
        var cache = new ContentCache(_dir, 250, 250, () => now += TimeSpan.FromSeconds(1));
        byte[] a = Enumerable.Repeat((byte)'a', 100).ToArray(), b = Enumerable.Repeat((byte)'b', 100).ToArray(), c = Enumerable.Repeat((byte)'c', 100).ToArray();
        await cache.FillAsync(Sha(a), new MemoryStream(a), default);
        await cache.FillAsync(Sha(b), new MemoryStream(b), default);
        (cache.TryOpen(Sha(a)))!.Dispose(); // a is now more recent than b

        await cache.FillAsync(Sha(c), new MemoryStream(c), default);

        Assert.True(cache.Contains(Sha(a)));
        Assert.False(cache.Contains(Sha(b)));
        Assert.True(cache.Contains(Sha(c)));
        Assert.True(cache.TotalBytes <= 250);
    }

    [Fact]
    public async Task Index_is_rebuilt_after_a_restart_and_interrupted_fills_are_removed()
    {
        byte[] data = Encoding.UTF8.GetBytes("persist");
        await new ContentCache(_dir, 1000, 1000).FillAsync(Sha(data), new MemoryStream(data), default);
        File.WriteAllText(Path.Combine(_dir, Sha(data)[..2], ".tmp-dead"), "partial");

        var reopened = new ContentCache(_dir, 1000, 1000);

        Assert.True(reopened.Contains(Sha(data)));
        Assert.Equal(data.Length, reopened.TotalBytes);
        Assert.False(File.Exists(Path.Combine(_dir, Sha(data)[..2], ".tmp-dead")));
    }
}

public class ContentRouteTests
{
    private const string Route = "/packages/files/pkg-1/download";
    private static string Sha(byte[] data) => Convert.ToHexString(SHA256.HashData(data)).ToLowerInvariant();

    private static HttpRequestMessage Get(string path, string? expectedSha, bool withDevice = true, string? range = null)
    {
        var r = new HttpRequestMessage(HttpMethod.Get, path);
        if (expectedSha is not null)
        {
            r.Headers.TryAddWithoutValidation("X-DMS-Expected-Sha256", expectedSha);
        }

        if (withDevice)
        {
            r.Headers.TryAddWithoutValidation("X-DMS-Device-Id", Dev.DeviceId);
        }

        if (range is not null)
        {
            r.Headers.TryAddWithoutValidation("Range", range);
        }

        return r;
    }

    private static HttpResponseMessage Bytes(byte[] data) => new(HttpStatusCode.OK) { Content = new ByteArrayContent(data) };

    [Fact]
    public async Task First_download_is_pulled_through_verified_and_cached_the_second_never_reaches_the_server()
    {
        byte[] data = new byte[300_000];
        RandomNumberGenerator.Fill(data);
        var up = new FakeUpstream { Responder = _ => Bytes(data) };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();

        HttpResponseMessage first = await client.SendAsync(Get(Route + "?expires=1&signature=abc", Sha(data)));
        Assert.Equal(data, await first.Content.ReadAsByteArrayAsync());
        Assert.Equal("cache-fill", first.Headers.GetValues("X-DMS-Relay").Single());
        Assert.Equal("/packages/files/pkg-1/download?expires=1&signature=abc", Assert.Single(up.Requests).PathAndQuery); // signed URL untouched

        HttpResponseMessage second = await client.SendAsync(Get(Route + "?expires=2&signature=def", Sha(data)));
        Assert.Equal(data, await second.Content.ReadAsByteArrayAsync());
        Assert.Equal("cache-hit", second.Headers.GetValues("X-DMS-Relay").Single());
        Assert.Single(up.Requests);
    }

    [Fact]
    public async Task A_hash_mismatch_is_refused_with_502_and_nothing_is_cached()
    {
        byte[] served = Encoding.UTF8.GetBytes("tampered");
        var up = new FakeUpstream { Responder = _ => Bytes(served) };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();

        HttpResponseMessage response = await client.SendAsync(Get(Route, Sha(Encoding.UTF8.GetBytes("expected"))));

        Assert.Equal(HttpStatusCode.BadGateway, response.StatusCode);
        Assert.Contains("relay_hash_mismatch", await response.Content.ReadAsStringAsync());
        Assert.Equal(0, factory.Get<ContentCache>().Count);
    }

    [Fact]
    public async Task Without_an_expected_hash_the_download_is_passed_through_and_not_cached()
    {
        byte[] data = Encoding.UTF8.GetBytes("plain");
        var up = new FakeUpstream { Responder = _ => Bytes(data) };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();

        HttpResponseMessage response = await client.SendAsync(Get(Route, null));

        Assert.Equal(data, await response.Content.ReadAsByteArrayAsync());
        Assert.Equal(0, factory.Get<ContentCache>().Count);
    }

    [Fact]
    public async Task Server_refusals_of_a_download_are_passed_through_and_not_cached()
    {
        var up = new FakeUpstream { Responder = _ => Dev.Json("{\"message\":\"Invalid signature.\"}", HttpStatusCode.Forbidden) };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();

        HttpResponseMessage response = await client.SendAsync(Get(Route, Sha([1])));

        Assert.Equal(HttpStatusCode.Forbidden, response.StatusCode);
        Assert.Equal(0, factory.Get<ContentCache>().Count);
    }

    [Fact]
    public async Task Cached_content_is_served_while_the_server_is_offline_and_supports_ranges()
    {
        byte[] data = Enumerable.Range(0, 1000).Select(i => (byte)(i % 251)).ToArray();
        var up = new FakeUpstream { Responder = _ => Bytes(data) };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();
        (await client.SendAsync(Get(Route, Sha(data)))).EnsureSuccessStatusCode();
        up.Online = false;

        HttpResponseMessage part = await client.SendAsync(Get(Route, Sha(data), range: "bytes=100-199"));

        Assert.Equal(HttpStatusCode.PartialContent, part.StatusCode);
        Assert.Equal("bytes 100-199/1000", part.Content.Headers.ContentRange!.ToString());
        Assert.Equal(data[100..200], await part.Content.ReadAsByteArrayAsync());

        HttpResponseMessage uncached = await client.SendAsync(Get("/packages/files/other/download", Sha([9, 9])));
        Assert.Equal(HttpStatusCode.ServiceUnavailable, uncached.StatusCode);
        Assert.True(uncached.Headers.Contains("Retry-After"));
    }

    [Fact]
    public async Task A_cache_hit_requires_a_device_id_header_by_default()
    {
        byte[] data = Encoding.UTF8.GetBytes("secret-package");
        var up = new FakeUpstream { Responder = _ => Bytes(data) };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();
        (await client.SendAsync(Get(Route, Sha(data)))).EnsureSuccessStatusCode();
        up.Online = false;

        HttpResponseMessage anonymous = await client.SendAsync(Get(Route, Sha(data), withDevice: false));

        Assert.Equal(HttpStatusCode.ServiceUnavailable, anonymous.StatusCode);
    }

    [Theory]
    [InlineData("bytes=0-9", 1000, true, 0, 9)]
    [InlineData("bytes=990-", 1000, true, 990, 999)]
    [InlineData("bytes=-10", 1000, true, 990, 999)]
    [InlineData("bytes=2000-", 1000, false, 0, 0)]
    [InlineData("garbage", 1000, false, 0, 0)]
    public void Range_parsing(string header, long length, bool ok, long start, long end)
    {
        Assert.Equal(ok, RelayHandler.TryParseRange(header, length, out long s, out long e));
        if (ok)
        {
            Assert.Equal((start, end), (s, e));
        }
    }
}
