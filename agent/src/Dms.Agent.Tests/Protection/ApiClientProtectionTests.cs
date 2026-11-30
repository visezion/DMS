using System.Net;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Transport;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>Answers the device endpoints with canned JSON and records what the agent sent. No network.</summary>
internal sealed class StubServer : HttpMessageHandler
{
    public List<(string Path, string Body)> Requests { get; } = [];

    public Func<string, string>? CheckinResponse { get; set; }

    public Func<string, HttpResponseMessage>? Custom { get; set; }

    protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
    {
        string body = request.Content is null ? string.Empty : await request.Content.ReadAsStringAsync(cancellationToken);
        string path = request.RequestUri!.AbsolutePath;
        Requests.Add((path, body));
        if (Custom is not null)
        {
            return Custom(path);
        }

        string json = path.EndsWith("device/checkin", StringComparison.Ordinal)
            ? CheckinResponse?.Invoke(body) ?? """{"server_time":"2026-11-27T10:00:00Z","commands":[],"bootstrap":{"checkin_interval_seconds":60}}"""
            : "{}";
        return new HttpResponseMessage(HttpStatusCode.OK) { Content = new StringContent(json, Encoding.UTF8, "application/json") };
    }

    public JsonDocument Body(int index) => JsonDocument.Parse(Requests[index].Body);
}

/// <summary>A reporter whose behaviour the test scripts.</summary>
internal sealed class FakeReporter : IProtectionReporter
{
    public JsonElement? Report { get; set; }

    public Exception? CollectFailure { get; set; }

    public Exception? AckFailure { get; set; }

    public List<ProtectionAckDto?> Acks { get; } = [];

    public Task<JsonElement?> CollectForCheckinAsync(CancellationToken cancellationToken) =>
        CollectFailure is not null ? throw CollectFailure : Task.FromResult(Report);

    public Task AcknowledgeAsync(ProtectionAckDto? acknowledgement, CancellationToken cancellationToken)
    {
        Acks.Add(acknowledgement);
        return AckFailure is not null ? throw AckFailure : Task.CompletedTask;
    }
}

[Collection("EnvironmentSerial")]
public sealed class ApiClientProtectionTests : IDisposable
{
    private const string Secret = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=";
    private readonly string _root = Path.Combine(Path.GetTempPath(), "dms-apiclient-tests", Guid.NewGuid().ToString("N"));
    private readonly string? _oldDeviceId = Environment.GetEnvironmentVariable("DMS_DEVICE_ID");
    private readonly string _deviceId = Guid.NewGuid().ToString();
    private readonly StubServer _server = new();

    public ApiClientProtectionTests()
    {
        Directory.CreateDirectory(Path.Combine(_root, "ProgramData"));
        Directory.CreateDirectory(Path.Combine(_root, "BaseDir"));
        // The device id comes from the environment (the real agent persists it there): point it at a test id so that the real one is never used.
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", _deviceId);
    }

    private ApiClient CreateClient(IProtectionReporter? reporter) => new(new ApiClientOptions
    {
        Bootstrap = AgentBootstrapConfiguration.Load(Path.Combine(_root, "ProgramData"), Path.Combine(_root, "BaseDir")),
        Http = new HttpClient(_server) { BaseAddress = new Uri("http://localhost/api/v1/") },
        Protection = reporter,
        InventoryCollector = _ => Task.FromResult(new Dictionary<string, object?>
        {
            ["basic_device_identity"] = new Dictionary<string, object?> { ["serial_number"] = "SN-1" },
        }),
        RuntimeDiagnosticsCollector = () => new Dictionary<string, object?> { ["uwf_supported"] = false, ["uwf_feature_enabled"] = false },
    });

    private static JsonElement Report(string state = "protected") =>
        JsonSerializer.SerializeToElement(new Dictionary<string, object?> { ["schema"] = "dms.protection-report.v1", ["source"] = "engine", ["effective_state"] = state });

    [Fact]
    public async Task Checkin_CarriesTheProtectionObject_AndKeepsTheLegacyKeys()
    {
        var reporter = new FakeReporter { Report = Report() };
        ApiClient client = CreateClient(reporter);

        await client.CheckinAsync(CancellationToken.None);

        using JsonDocument body = _server.Body(0);
        JsonElement root = body.RootElement;
        Assert.Equal("dms.protection-report.v1", root.GetProperty("protection").GetProperty("schema").GetString());
        Assert.Equal("protected", root.GetProperty("protection").GetProperty("effective_state").GetString());
        foreach (string key in new[] { "device_id", "agent_version", "agent_build", "hostname", "os_name", "os_version", "serial_number", "checkin_id", "inventory", "runtime_diagnostics", "uwf_status" })
        {
            Assert.True(root.TryGetProperty(key, out _), $"missing legacy key {key}");
        }

        Assert.Equal(_deviceId, root.GetProperty("device_id").GetString());
        Assert.Equal("SN-1", root.GetProperty("serial_number").GetString());
        Assert.False(root.GetProperty("runtime_diagnostics").GetProperty("uwf_supported").GetBoolean());
    }

    [Fact]
    public async Task StartupReport_SendsOnlyIdentityAndProtection_ToTheHeartbeatEndpoint_WithoutInventory()
    {
        var reporter = new FakeReporter { Report = Report("protected") };
        _server.Custom = _ => new HttpResponseMessage(HttpStatusCode.OK)
        {
            Content = new StringContent("""{"ok":true,"protection_ack":{"recovery_key_id":"key-1","event_ids":[]}}""", Encoding.UTF8, "application/json"),
        };
        ApiClient client = CreateClient(reporter);

        bool sent = await client.SendStartupProtectionReportAsync(CancellationToken.None);

        Assert.True(sent);
        Assert.Single(_server.Requests);
        Assert.EndsWith("device/heartbeat", _server.Requests[0].Path);
        using JsonDocument body = _server.Body(0);
        JsonElement root = body.RootElement;
        Assert.Equal(_deviceId, root.GetProperty("device_id").GetString());
        Assert.Equal("protected", root.GetProperty("protection").GetProperty("effective_state").GetString());
        Assert.True(root.TryGetProperty("agent_version", out _));
        Assert.False(root.TryGetProperty("inventory", out _)); // the heavy part waits for the normal check-in
        Assert.Single(reporter.Acks); // the server's acknowledgement is forwarded like a check-in's
    }

    [Fact]
    public async Task StartupReport_IsSkipped_WhenThereIsNoReport_OrNoDevice_OrTheServerRefuses()
    {
        Assert.False(await CreateClient(new FakeReporter { Report = null }).SendStartupProtectionReportAsync(CancellationToken.None));
        Assert.False(await CreateClient(null).SendStartupProtectionReportAsync(CancellationToken.None));
        Assert.Empty(_server.Requests);

        _server.Custom = _ => new HttpResponseMessage(HttpStatusCode.InternalServerError);
        Assert.False(await CreateClient(new FakeReporter { Report = Report() }).SendStartupProtectionReportAsync(CancellationToken.None));

        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", null);
        _server.Requests.Clear();
        _server.Custom = null;
        Assert.False(await CreateClient(new FakeReporter { Report = Report() }).SendStartupProtectionReportAsync(CancellationToken.None));
        Assert.Empty(_server.Requests);
    }

    [Fact]
    public async Task StartupReport_NeverThrows_WhenTheReporterFails()
    {
        var reporter = new FakeReporter { Report = Report(), CollectFailure = new InvalidOperationException("engine busy") };
        Assert.False(await CreateClient(reporter).SendStartupProtectionReportAsync(CancellationToken.None));
    }

    [Fact]
    public async Task Checkin_OmitsTheProtectionObject_WhenThereIsNoReport()
    {
        ApiClient client = CreateClient(new FakeReporter { Report = null });
        await client.CheckinAsync(CancellationToken.None);

        using JsonDocument body = _server.Body(0);
        Assert.False(body.RootElement.TryGetProperty("protection", out _)); // absent, not null: older servers and the contract treat absence as "nothing to say"

        ApiClient withoutReporter = CreateClient(null);
        await withoutReporter.CheckinAsync(CancellationToken.None);
        using JsonDocument second = _server.Body(1);
        Assert.False(second.RootElement.TryGetProperty("protection", out _));
    }

    [Fact]
    public async Task Checkin_SurvivesAReporterThatThrows()
    {
        ApiClient client = CreateClient(new FakeReporter { CollectFailure = new InvalidOperationException("probe blew up") });

        CheckinResponseDto response = await client.CheckinAsync(CancellationToken.None);

        Assert.NotNull(response);
        using JsonDocument body = _server.Body(0);
        Assert.False(body.RootElement.TryGetProperty("protection", out _));
        Assert.True(body.RootElement.TryGetProperty("inventory", out _));
    }

    [Fact]
    public async Task Checkin_ForwardsTheProtectionAck_ToTheReporter()
    {
        var reporter = new FakeReporter { Report = Report() };
        _server.CheckinResponse = _ => """
            {"server_time":"2026-11-27T10:00:00Z","commands":[],"protection_ack":{"recovery_key_id":"key-1","event_ids":["11111111-1111-1111-1111-111111111111","22222222-2222-2222-2222-222222222222"]}}
            """;
        ApiClient client = CreateClient(reporter);

        CheckinResponseDto response = await client.CheckinAsync(CancellationToken.None);

        ProtectionAckDto ack = Assert.Single(reporter.Acks)!;
        Assert.Equal("key-1", ack.RecoveryKeyId);
        Assert.Equal(2, ack.EventIds!.Count);
        Assert.Equal("key-1", response.ProtectionAck!.RecoveryKeyId);
    }

    [Fact]
    public async Task Checkin_WithoutAnAck_DoesNotCallAcknowledge_AndAFailingAckDoesNotBreakTheCheckin()
    {
        var reporter = new FakeReporter { Report = Report() };
        ApiClient client = CreateClient(reporter);
        await client.CheckinAsync(CancellationToken.None);
        Assert.Empty(reporter.Acks);

        _server.CheckinResponse = _ => """{"server_time":"2026-11-27T10:00:00Z","commands":[],"protection_ack":{"recovery_key_id":"key-1","event_ids":[]}}""";
        reporter.AckFailure = new InvalidOperationException("engine rejected the key id");
        CheckinResponseDto response = await client.CheckinAsync(CancellationToken.None);

        Assert.NotNull(response);
        Assert.Single(reporter.Acks);
    }

    [Fact]
    public async Task JobResult_WithAProtectionReport_ForwardsTheAckOfTheResponse()
    {
        var reporter = new FakeReporter();
        _server.Custom = path => new HttpResponseMessage(HttpStatusCode.OK)
        {
            Content = new StringContent("""{"status":"ok","protection_ack":{"recovery_key_id":"key-9","event_ids":["33333333-3333-3333-3333-333333333333"]}}""", Encoding.UTF8, "application/json"),
        };
        ApiClient client = CreateClient(reporter);

        await client.ResultAsync(
            Guid.NewGuid().ToString(), "success", 0,
            new Dictionary<string, object?> { ["message"] = "ok", ["protection"] = Report() },
            new Dictionary<string, object?>(),
            CancellationToken.None);

        ProtectionAckDto ack = Assert.Single(reporter.Acks)!;
        Assert.Equal("key-9", ack.RecoveryKeyId);
        Assert.Equal(["33333333-3333-3333-3333-333333333333"], ack.EventIds);
    }

    [Fact]
    public async Task JobResult_WithoutAReport_IsPostedAsBefore_AndItsBodyIsNotInterpreted()
    {
        var reporter = new FakeReporter();
        _server.Custom = _ => new HttpResponseMessage(HttpStatusCode.OK) { Content = new StringContent("<html>not json</html>") };
        ApiClient client = CreateClient(reporter);

        await client.ResultAsync(Guid.NewGuid().ToString(), "success", 0, new { stdout = "hello" }, new Dictionary<string, object?>(), CancellationToken.None);

        Assert.Empty(reporter.Acks);
        using JsonDocument body = _server.Body(0);
        Assert.Equal("hello", body.RootElement.GetProperty("result_payload").GetProperty("stdout").GetString());
    }

    [Fact]
    public async Task JobResult_WithAnUnreadableAckBody_StillCountsAsPosted()
    {
        var reporter = new FakeReporter();
        _server.Custom = _ => new HttpResponseMessage(HttpStatusCode.OK) { Content = new StringContent("<html>not json</html>") };
        ApiClient client = CreateClient(reporter);

        await client.ResultAsync(
            Guid.NewGuid().ToString(), "success", 0,
            new Dictionary<string, object?> { ["protection"] = Report() }, new Dictionary<string, object?>(), CancellationToken.None);

        Assert.Empty(reporter.Acks);
        Assert.Single(_server.Requests);
    }

    [Fact]
    public async Task EndToEnd_TheRecoveryKeyIsSentOnce_ThenAcknowledged_AndNeverLoggedOrWritten()
    {
        using var env = new TestEnv();
        env.Engine.RecoveryKey = new Dms.Freeze.Core.Models.RecoveryKeyReport { KeyId = "key-1", SecretB64 = Secret };
        env.Engine.Events.Add(new Dms.Freeze.Core.Models.EngineEvent
        {
            Id = "44444444-4444-4444-4444-444444444444", Type = "boot_detected", Severity = Dms.Freeze.Core.Models.EventSeverity.Info, OccurredAt = env.Clock.Now,
        });
        var source = new ScriptedReportSource { Handler = options => env.Engine.BuildReport(options.IncludeRecoveryKey) };
        env.ReportSource = source;
        env.EnginePipeExists = true;
        env.RebuildRuntime();
        _server.CheckinResponse = body =>
        {
            // The server stores what it received and acknowledges it (contract 2.1).
            using JsonDocument report = JsonDocument.Parse(body);
            JsonElement protection = report.RootElement.GetProperty("protection");
            string? keyId = protection.TryGetProperty("recovery_key", out JsonElement key) && key.ValueKind == JsonValueKind.Object ? key.GetProperty("key_id").GetString() : null;
            string[] events = protection.GetProperty("events").EnumerateArray().Select(e => e.GetProperty("id").GetString()!).ToArray();
            return JsonSerializer.Serialize(new
            {
                server_time = "2026-11-27T10:00:00Z",
                commands = Array.Empty<object>(),
                protection_ack = new { recovery_key_id = keyId, event_ids = events },
            });
        };
        ApiClient client = CreateClient(env.Reports);

        await client.CheckinAsync(CancellationToken.None);
        await client.CheckinAsync(CancellationToken.None);

        // First check-in: the key and the event travel. The engine is told they were stored.
        Assert.Contains(Secret, _server.Requests[0].Body);
        Assert.Equal("key-1", env.Engine.AckedKeyId);
        Assert.Equal(["44444444-4444-4444-4444-444444444444"], env.Engine.AckedEventIds);

        // Second check-in: the engine no longer sends the key or the event.
        Assert.DoesNotContain(Secret, _server.Requests[1].Body);
        using (JsonDocument second = _server.Body(1))
        {
            Assert.Equal(JsonValueKind.Null, second.RootElement.GetProperty("protection").GetProperty("recovery_key").ValueKind);
            Assert.Empty(second.RootElement.GetProperty("protection").GetProperty("events").EnumerateArray());
        }

        // It never reached a log or a file.
        Assert.DoesNotContain(Secret, env.Log.Text);
        Assert.DoesNotContain(Secret, env.AllFileText());
        Assert.DoesNotContain(Secret, AllFilesUnder(_root));
    }

    private static string AllFilesUnder(string root) =>
        string.Join(Environment.NewLine, Directory.EnumerateFiles(root, "*", SearchOption.AllDirectories).Select(f => File.ReadAllText(f)));

    public void Dispose()
    {
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", _oldDeviceId);
        _server.Dispose();
        try
        {
            if (Directory.Exists(_root))
            {
                Directory.Delete(_root, recursive: true);
            }
        }
        catch
        {
            // Best effort.
        }
    }
}
