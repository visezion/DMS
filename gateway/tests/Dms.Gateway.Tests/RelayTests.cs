using System.Net;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Dms.Gateway;
using Xunit;

namespace Dms.Gateway.Tests;

public class PassThroughTests
{
    [Fact]
    public async Task Online_request_reaches_the_server_byte_for_byte_and_the_answer_comes_back_unchanged()
    {
        var up = new FakeUpstream();
        up.Responder = _ => new HttpResponseMessage(HttpStatusCode.Created)
        {
            Content = new ByteArrayContent(Encoding.UTF8.GetBytes("{\"ok\" :  true,\"unicode\":\"é中\"}")),
            Headers = { { "X-Server-Marker", "abc" } },
        };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();

        // Odd whitespace and non-ASCII: any re-serialisation would change the body hash the device signed.
        string body = "{ \"a\" :1,\"name\":\"Zürich 中\",\"x\":[ 1, 2 ]}\n";
        HttpRequestMessage request = Dev.Signed("/api/v1/device/job-result?x=a%2Fb&y=1", body, "nonce-1");
        HttpResponseMessage response = await client.SendAsync(request);

        Assert.Equal(HttpStatusCode.Created, response.StatusCode);
        Assert.Equal("abc", response.Headers.GetValues("X-Server-Marker").Single());
        Assert.Equal("{\"ok\" :  true,\"unicode\":\"é中\"}", await response.Content.ReadAsStringAsync());

        Recorded seen = Assert.Single(up.Seen("job-result"));
        Assert.Equal("POST", seen.Method);
        Assert.Equal("/api/v1/device/job-result?x=a%2Fb&y=1", seen.PathAndQuery); // the signature covers path and query
        Assert.Equal(Encoding.UTF8.GetBytes(body), seen.Body);
        foreach (string name in new[] { "X-DMS-Device-Id", "X-DMS-Timestamp", "X-DMS-Nonce", "X-DMS-Signature" })
        {
            Assert.Equal(string.Join(",", request.Headers.GetValues(name)), seen.Header(name));
        }

        Assert.Equal("application/json; charset=utf-8", seen.Header("Content-Type"));
        Assert.Equal(0, factory.Get<RelayStore>().Stats().Pending);
    }

    [Fact]
    public async Task Server_errors_that_are_not_gateway_errors_are_passed_through_not_queued()
    {
        var up = new FakeUpstream { Responder = _ => Dev.Json("{\"reason\":\"invalid_signature\"}", HttpStatusCode.Unauthorized) };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();

        HttpResponseMessage response = await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", "n1"));

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
        Assert.Contains("invalid_signature", await response.Content.ReadAsStringAsync());
        Assert.Equal(0, factory.Get<RelayStore>().Stats().Pending);
    }

    [Fact]
    public async Task Paths_outside_the_device_api_and_the_content_routes_are_not_served()
    {
        using var factory = new RelayFactory(new FakeUpstream());
        using HttpClient client = factory.CreateClient();

        Assert.Equal(HttpStatusCode.NotFound, (await client.GetAsync("/api/v1/auth/me")).StatusCode);
        Assert.Equal(HttpStatusCode.NotFound, (await client.GetAsync("/admin")).StatusCode);
        Assert.Empty(factory.Upstream.Requests);
    }

    [Fact]
    public async Task Enrolment_is_never_queued()
    {
        var up = new FakeUpstream { Online = false };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();

        HttpResponseMessage response = await client.SendAsync(Dev.Signed("/api/v1/device/enroll", "{}", "n1"));

        Assert.Equal(HttpStatusCode.ServiceUnavailable, response.StatusCode);
        Assert.True(response.Headers.Contains("Retry-After"));
        Assert.Equal(0, factory.Get<RelayStore>().Stats().Pending);
    }
}

public class OfflineBehaviourTests
{
    private static async Task WarmCheckinAsync(RelayFactory factory, HttpClient client, params string[] commands)
    {
        factory.Upstream.Responder = _ => Dev.Json("{\"server_time\":\"" + DateTimeOffset.UtcNow.ToString("O") + "\",\"commands\":[" + string.Join(",", commands) + "],\"bootstrap\":{\"checkin_interval_seconds\":60}}");
        HttpResponseMessage online = await client.SendAsync(Dev.Signed("/api/v1/device/checkin", "{\"device_id\":\"x\"}", "warm-" + Guid.NewGuid().ToString("N")));
        online.EnsureSuccessStatusCode();
    }

    [Fact]
    public async Task Offline_checkin_is_answered_with_the_cached_signed_envelopes_verbatim_in_sequence_order_with_retry_after()
    {
        var up = new FakeUpstream();
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();
        DateTimeOffset expires = DateTimeOffset.UtcNow.AddHours(1);
        string c2 = Dev.Command("run-2", 2, expires);
        string c1 = Dev.Command("run-1", 1, expires);
        await WarmCheckinAsync(factory, client, c2, c1);

        up.Online = false;
        HttpResponseMessage offline = await client.SendAsync(Dev.Signed("/api/v1/device/checkin", "{}", "offline-1"));

        Assert.Equal(HttpStatusCode.OK, offline.StatusCode);
        Assert.True(offline.Headers.Contains("Retry-After"));
        Assert.Equal("offline-cached-commands", offline.Headers.GetValues("X-DMS-Relay").Single());
        using JsonDocument doc = JsonDocument.Parse(await offline.Content.ReadAsStringAsync());
        JsonElement[] commands = doc.RootElement.GetProperty("commands").EnumerateArray().ToArray();
        Assert.Equal(new[] { "run-1", "run-2" }, commands.Select(c => c.GetProperty("envelope").GetProperty("command_id").GetString()).ToArray());
        // The relay does not re-encode: the signed content is exactly what the server produced.
        Assert.Equal(c1, commands[0].GetRawText());
        Assert.Equal(c2, commands[1].GetRawText());
        Assert.Equal(JsonValueKind.Null, doc.RootElement.GetProperty("bootstrap").ValueKind);
    }

    [Fact]
    public async Task Expired_and_acknowledged_envelopes_are_not_served()
    {
        var up = new FakeUpstream();
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();
        await WarmCheckinAsync(factory, client,
            Dev.Command("live", 3, DateTimeOffset.UtcNow.AddHours(1)),
            Dev.Command("expired", 1, DateTimeOffset.UtcNow.AddSeconds(-5)),
            Dev.Command("acked", 2, DateTimeOffset.UtcNow.AddHours(1)));
        (await client.SendAsync(Dev.Signed("/api/v1/device/job-ack", "{\"job_run_id\":\"acked\",\"device_id\":\"" + Dev.DeviceId + "\"}", "ack-1"))).EnsureSuccessStatusCode();

        up.Online = false;
        HttpResponseMessage offline = await client.SendAsync(Dev.Signed("/api/v1/device/checkin", "{}", "offline-1"));

        using JsonDocument doc = JsonDocument.Parse(await offline.Content.ReadAsStringAsync());
        Assert.Equal(new[] { "live" }, doc.RootElement.GetProperty("commands").EnumerateArray().Select(c => c.GetProperty("envelope").GetProperty("command_id").GetString()).ToArray());
    }

    [Fact]
    public async Task Offline_results_are_stored_acknowledged_with_202_and_deduplicated_by_nonce()
    {
        var up = new FakeUpstream { Online = false };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();

        HttpResponseMessage first = await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{\"job_run_id\":\"r1\"}", "same-nonce"));
        HttpResponseMessage retry = await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{\"job_run_id\":\"r1\"}", "same-nonce"));

        Assert.Equal(HttpStatusCode.Accepted, first.StatusCode);
        Assert.Equal(HttpStatusCode.Accepted, retry.StatusCode);
        Assert.True(first.Headers.Contains("Retry-After"));
        Assert.Equal(1, factory.Get<RelayStore>().Stats().Pending);
    }

    [Fact]
    public async Task Unsigned_requests_are_not_queued()
    {
        using var factory = new RelayFactory(new FakeUpstream { Online = false });
        using HttpClient client = factory.CreateClient();

        HttpResponseMessage response = await client.PostAsync("/api/v1/device/job-result", new StringContent("{}", Encoding.UTF8, "application/json"));

        Assert.Equal(HttpStatusCode.ServiceUnavailable, response.StatusCode);
        Assert.Equal(0, factory.Get<RelayStore>().Stats().Pending);
    }

    [Fact]
    public async Task A_full_queue_refuses_results_with_503_so_the_agent_keeps_its_own_copy()
    {
        var up = new FakeUpstream { Online = false };
        using var factory = new RelayFactory(up, new() { ["Gateway:Queue:MaxItems"] = "2", ["Gateway:Queue:MaxItemsPerDevice"] = "100" });
        using HttpClient client = factory.CreateClient();

        Assert.Equal(HttpStatusCode.Accepted, (await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", "a"))).StatusCode);
        Assert.Equal(HttpStatusCode.Accepted, (await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", "b"))).StatusCode);
        HttpResponseMessage full = await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", "c"));

        Assert.Equal(HttpStatusCode.ServiceUnavailable, full.StatusCode);
        Assert.Equal(2, factory.Get<RelayStore>().Stats().Pending);
    }

    [Fact]
    public async Task Per_device_quota_stops_one_source_from_filling_the_queue()
    {
        using var factory = new RelayFactory(new FakeUpstream { Online = false }, new() { ["Gateway:Queue:MaxItemsPerDevice"] = "1" });
        using HttpClient client = factory.CreateClient();

        Assert.Equal(HttpStatusCode.Accepted, (await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", "a"))).StatusCode);
        Assert.Equal(HttpStatusCode.ServiceUnavailable, (await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", "b"))).StatusCode);
        Assert.Equal(HttpStatusCode.Accepted, (await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", "c", deviceId: "11111111-2222-3333-4444-555555555555"))).StatusCode);
    }

    [Fact]
    public async Task Keyset_is_cached_and_served_offline_but_other_reads_are_503()
    {
        var up = new FakeUpstream { Responder = _ => Dev.Json("{\"schema\":\"dms.keyset.v1\",\"keys\":[],\"root_signature\":{\"sig\":\"zz\"}}") };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();
        (await client.GetAsync("/api/v1/device/keyset")).EnsureSuccessStatusCode();

        up.Online = false;
        HttpResponseMessage cached = await client.GetAsync("/api/v1/device/keyset");
        HttpResponseMessage policies = await client.GetAsync("/api/v1/device/policies");

        Assert.Equal(HttpStatusCode.OK, cached.StatusCode);
        Assert.Equal("{\"schema\":\"dms.keyset.v1\",\"keys\":[],\"root_signature\":{\"sig\":\"zz\"}}", await cached.Content.ReadAsStringAsync());
        Assert.Equal(HttpStatusCode.ServiceUnavailable, policies.StatusCode);
    }

    [Fact]
    public async Task Proxy_mode_never_queues()
    {
        using var factory = new RelayFactory(new FakeUpstream { Online = false }, new() { ["Gateway:Mode"] = "proxy" });
        using HttpClient client = factory.CreateClient();

        HttpResponseMessage response = await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", "a"));

        Assert.Equal(HttpStatusCode.ServiceUnavailable, response.StatusCode);
        Assert.Equal(0, factory.Get<RelayStore>().Stats().Pending);
    }

    [Fact]
    public async Task Gateway_type_answers_count_as_offline()
    {
        var up = new FakeUpstream { Responder = _ => new HttpResponseMessage(HttpStatusCode.BadGateway) };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();

        HttpResponseMessage response = await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", "a"));

        Assert.Equal(HttpStatusCode.Accepted, response.StatusCode);
        Assert.False(factory.Get<UpstreamHealth>().Online);
    }
}

public class StoreAndForwardTests
{
    [Fact]
    public async Task Queue_is_delivered_in_arrival_order_with_original_signature_headers_body_and_a_valid_relay_attestation_then_not_again()
    {
        var up = new FakeUpstream { Online = false };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();
        long oldTs = DateTimeOffset.UtcNow.AddHours(-3).ToUnixTimeSeconds();
        var requests = new List<HttpRequestMessage>();
        for (int i = 1; i <= 3; i++)
        {
            HttpRequestMessage r = Dev.Signed("/api/v1/device/job-result", $"{{\"job_run_id\":\"r{i}\",\"status\":\"success\"}}", $"nonce-{i}", oldTs + i);
            requests.Add(r);
            Assert.Equal(HttpStatusCode.Accepted, (await client.SendAsync(r)).StatusCode);
        }

        factory.ServerBack();
        DrainResult result = await factory.Get<QueueDrainer>().DrainOnceAsync(CancellationToken.None);

        Assert.Equal(3, result.Delivered);
        Assert.Equal(0, result.Remaining);
        List<Recorded> sent = up.Seen("job-result");
        Assert.Equal(new[] { "nonce-1", "nonce-2", "nonce-3" }, sent.Select(s => s.Header("X-DMS-Nonce")).ToArray());
        RelayIdentity identity = factory.Get<RelayIdentity>();
        for (int i = 0; i < 3; i++)
        {
            Recorded s = sent[i];
            Assert.Equal(Encoding.UTF8.GetBytes($"{{\"job_run_id\":\"r{i + 1}\",\"status\":\"success\"}}"), s.Body);
            Assert.Equal(requests[i].Headers.GetValues("X-DMS-Signature").Single(), s.Header("X-DMS-Signature"));
            Assert.Equal((oldTs + i + 1).ToString(), s.Header("X-DMS-Timestamp")); // the device's own timestamp, never refreshed
            Assert.Equal("1", s.Header("X-DMS-Relayed"));
            Assert.Equal(identity.RelayId, s.Header("X-DMS-Relay-Id"));
            string received = s.Header("X-DMS-Relay-Received-At")!;
            string text = RelayIdentity.AttestationText(identity.RelayId, Dev.DeviceId, s.Header("X-DMS-Nonce")!, long.Parse(received),
                Convert.ToHexString(SHA256.HashData(s.Body)).ToLowerInvariant(), s.Header("X-DMS-Signature")!);
            Assert.True(RelayIdentity.Verify(identity.PublicKeyBase64, text, s.Header("X-DMS-Relay-Signature")!));
        }

        int before = up.Requests.Count;
        DrainResult again = await factory.Get<QueueDrainer>().DrainOnceAsync(CancellationToken.None);
        Assert.Equal(0, again.Delivered);
        Assert.Equal(before, up.Requests.Count);
    }

    [Fact]
    public async Task A_transient_failure_stops_the_round_keeps_the_order_and_resumes_where_it_left_off()
    {
        var up = new FakeUpstream { Online = false };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();
        for (int i = 1; i <= 3; i++)
        {
            await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", $"n{i}"));
        }

        factory.ServerBack();
        int calls = 0;
        up.Responder = r => ++calls == 2 ? new HttpResponseMessage(HttpStatusCode.ServiceUnavailable) : Dev.Json("{}");
        DrainResult first = await factory.Get<QueueDrainer>().DrainOnceAsync(CancellationToken.None);
        Assert.Equal(1, first.Delivered);
        Assert.True(first.UpstreamFailed);
        Assert.Equal(2, first.Remaining);

        factory.ServerBack();
        up.Responder = _ => Dev.Json("{}");
        DrainResult second = await factory.Get<QueueDrainer>().DrainOnceAsync(CancellationToken.None);
        Assert.Equal(2, second.Delivered);
        Assert.Equal(new[] { "n1", "n2", "n2", "n3" }, up.Seen("job-result").Select(s => s.Header("X-DMS-Nonce")).ToArray());
    }

    [Fact]
    public async Task Replay_detected_counts_as_delivered_other_refusals_are_rejected_and_do_not_block_the_rest()
    {
        var up = new FakeUpstream { Online = false };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();
        foreach (string n in new[] { "dup", "bad", "good" })
        {
            await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", n));
        }

        factory.ServerBack();
        up.Responder = r => r.Header("X-DMS-Nonce") switch
        {
            "dup" => Dev.Json("{\"reason\":\"replay_detected\"}", HttpStatusCode.Unauthorized),
            "bad" => Dev.Json("{\"reason\":\"timestamp_out_of_window\"}", HttpStatusCode.Unauthorized),
            _ => Dev.Json("{}"),
        };
        DrainResult result = await factory.Get<QueueDrainer>().DrainOnceAsync(CancellationToken.None);

        Assert.Equal(2, result.Delivered);
        Assert.Equal(1, result.Rejected);
        Assert.Equal(0, result.Remaining);
        QueueStats stats = factory.Get<RelayStore>().Stats();
        Assert.Equal(1, stats.Rejected);
    }

    [Fact]
    public async Task Checkins_outside_the_servers_replay_window_are_dropped_not_sent_and_results_are_always_sent()
    {
        var up = new FakeUpstream { Online = false };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();
        await client.SendAsync(Dev.Signed("/api/v1/device/checkin", "{}", "chk"));
        await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", "res"));
        Assert.Equal(2, factory.Get<RelayStore>().Stats().Pending);

        factory.ServerBack();
        var drainer = new QueueDrainer(factory.Get<GatewayOptions>(), factory.Get<RelayStore>(), factory.Get<UpstreamClient>(), factory.Get<RelayIdentity>(),
            Microsoft.Extensions.Logging.Abstractions.NullLogger<QueueDrainer>.Instance, () => DateTimeOffset.UtcNow.AddMinutes(10));
        DrainResult result = await drainer.DrainOnceAsync(CancellationToken.None);

        Assert.Equal(1, result.Dropped);
        Assert.Equal(1, result.Delivered);
        Assert.Empty(up.Seen("checkin"));
        Assert.Single(up.Seen("job-result"));
    }

    [Fact]
    public async Task Newer_checkin_replaces_the_older_one_of_the_same_device()
    {
        var up = new FakeUpstream { Online = false };
        using var factory = new RelayFactory(up);
        using HttpClient client = factory.CreateClient();
        await client.SendAsync(Dev.Signed("/api/v1/device/checkin", "{}", "c1"));
        await client.SendAsync(Dev.Signed("/api/v1/device/checkin", "{}", "c2"));

        Assert.Equal(1, factory.Get<RelayStore>().Stats().Pending);
        factory.ServerBack();
        await factory.Get<QueueDrainer>().DrainOnceAsync(CancellationToken.None);
        Assert.Equal(new[] { "c2" }, up.Seen("checkin").Select(s => s.Header("X-DMS-Nonce")).ToArray());
    }

    [Fact]
    public void Queue_survives_a_restart()
    {
        string dir = Path.Combine(Path.GetTempPath(), "dms-gw-store-" + Guid.NewGuid().ToString("N"));
        try
        {
            string db = Path.Combine(dir, "relay.db");
            var store = new RelayStore(db);
            store.Enqueue(new QueuedRequest(0, "id1", Dev.DeviceId, QueueKind.Durable, "POST", "/api/v1/device/job-result", new() { ["X-DMS-Nonce"] = ["n"] }, [1, 2, 3], 100, null, 0), 10, 1000);

            var reopened = new RelayStore(db);
            QueuedRequest item = Assert.Single(reopened.PeekPending(10));
            Assert.Equal(new byte[] { 1, 2, 3 }, item.Body);
            Assert.Equal("n", item.Headers["X-DMS-Nonce"][0]);
        }
        finally
        {
            Microsoft.Data.Sqlite.SqliteConnection.ClearAllPools();
            Directory.Delete(dir, true);
        }
    }

    [Fact]
    public async Task Bulk_telemetry_makes_room_by_dropping_the_oldest_bulk_item_but_never_a_result()
    {
        var up = new FakeUpstream { Online = false };
        using var factory = new RelayFactory(up, new() { ["Gateway:Queue:MaxItems"] = "2" });
        using HttpClient client = factory.CreateClient();
        await client.SendAsync(Dev.Signed("/api/v1/device/job-result", "{}", "res"));
        await client.SendAsync(Dev.Signed("/api/v1/device/behavior-log", "{}", "b1"));
        HttpResponseMessage third = await client.SendAsync(Dev.Signed("/api/v1/device/behavior-log", "{}", "b2"));

        Assert.Equal(HttpStatusCode.Accepted, third.StatusCode);
        factory.ServerBack();
        await factory.Get<QueueDrainer>().DrainOnceAsync(CancellationToken.None);
        Assert.Equal(new[] { "res", "b2" }, up.Seen("/device/").Select(s => s.Header("X-DMS-Nonce")).ToArray());
    }
}

public class RelayIdentityTests
{
    [Fact]
    public async Task Enrolment_and_signed_heartbeat_verify_with_the_relay_public_key_and_carry_no_device_data()
    {
        var up = new FakeUpstream();
        using var factory = new RelayFactory(up, new() { ["Gateway:Identity:EnrolmentToken"] = "tok-123", ["Gateway:Identity:RelayId"] = "branch-a" });
        RelayRegistrar registrar = factory.Get<RelayRegistrar>();

        Assert.True(await registrar.EnrolIfNeededAsync(CancellationToken.None));
        Assert.True(await registrar.HeartbeatAsync(new { relay_id = "branch-a", queue = new { pending = 0 } }, CancellationToken.None));

        RelayIdentity identity = factory.Get<RelayIdentity>();
        Recorded enrol = Assert.Single(up.Seen("relay/enroll"));
        using JsonDocument doc = JsonDocument.Parse(enrol.Body);
        Assert.Equal(identity.PublicKeyBase64, doc.RootElement.GetProperty("public_key_base64").GetString());
        Assert.Equal("tok-123", doc.RootElement.GetProperty("enrolment_token").GetString());

        Recorded hb = Assert.Single(up.Seen("relay/heartbeat"));
        string text = RelayIdentity.RequestText("POST", "/api/v1/relay/heartbeat", hb.Header("X-DMS-Relay-Timestamp")!, hb.Header("X-DMS-Relay-Nonce")!, "branch-a",
            Convert.ToHexString(SHA256.HashData(hb.Body)).ToLowerInvariant());
        Assert.True(RelayIdentity.Verify(identity.PublicKeyBase64, text, hb.Header("X-DMS-Relay-Signature")!));
        Assert.False(RelayIdentity.Verify(identity.PublicKeyBase64, text + "x", hb.Header("X-DMS-Relay-Signature")!));
    }

    [Fact]
    public void The_key_is_stable_across_restarts()
    {
        string dir = Path.Combine(Path.GetTempPath(), "dms-gw-id-" + Guid.NewGuid().ToString("N"));
        try
        {
            string path = Path.Combine(dir, "k.b64");
            Assert.Equal(new RelayIdentity(path, "r").PublicKeyBase64, new RelayIdentity(path, "r").PublicKeyBase64);
        }
        finally
        {
            Directory.Delete(dir, true);
        }
    }
}
