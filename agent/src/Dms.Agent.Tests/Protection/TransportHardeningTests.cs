using System.Text.Json;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Transport;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>The engine's recovery key does not travel in clear text to another computer.</summary>
public class RecoveryKeyGuardTests
{
    private const string Secret = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=";

    private static readonly Uri Remote = new("http://dms.example/api/v1/");

    private static JsonElement Report(bool withKey = true, string[]? existingWarnings = null)
    {
        var report = new Dictionary<string, object?>
        {
            ["schema"] = "dms.protection-report.v1",
            ["source"] = "engine",
            ["effective_state"] = "protected",
            ["recovery_key"] = withKey ? new { key_id = "key-1", secret_b64 = Secret } : null,
        };
        if (existingWarnings is not null)
        {
            report["errors"] = existingWarnings.Select(m => new { code = "internal_error", message = m, severity = "info" }).ToArray();
        }

        return JsonSerializer.SerializeToElement(report);
    }

    private static string? NoVariable(string name) => null;

    [Theory]
    [InlineData("https://dms.example/api/v1/", true)]
    [InlineData("HTTPS://DMS.EXAMPLE/", true)]
    [InlineData("http://localhost/api/v1/", true)]
    [InlineData("http://127.0.0.1:8000/api/v1/", true)]
    [InlineData("http://[::1]:8000/api/v1/", true)]
    [InlineData("http://dms.example/api/v1/", false)]
    [InlineData("http://192.168.1.10/api/v1/", false)]
    [InlineData("http://localhost.example.com/", false)]
    [InlineData("http://10.0.0.1:8080/", false)]
    public void OnlyHttps_AndThisComputerItself_AreSecureTransports(string address, bool secure)
    {
        Assert.Equal(secure, RecoveryKeyGuard.TransportIsSecure(new Uri(address)));
    }

    [Fact]
    public void WithoutAnAddress_NothingIsSecure()
    {
        Assert.False(RecoveryKeyGuard.TransportIsSecure(null));
    }

    [Theory]
    [InlineData("true", true)]
    [InlineData("TRUE", true)]
    [InlineData("True", true)]
    [InlineData("1", false)]
    [InlineData("yes", false)]
    [InlineData("on", false)]
    [InlineData("", false)]
    [InlineData(" true", false)]
    [InlineData(null, false)]
    public void TheOptIn_IsOnlyTheWordTrue(string? value, bool allowed)
    {
        Assert.Equal(allowed, RecoveryKeyGuard.InsecureAllowed(_ => value));
    }

    [Fact]
    public void TheOptIn_IsReadFromTheNamedVariable()
    {
        string? asked = null;

        RecoveryKeyGuard.InsecureAllowed(name =>
        {
            asked = name;
            return null;
        });

        Assert.Equal("DMS_ALLOW_INSECURE_RECOVERY_KEY", asked);
    }

    [Fact]
    public void OverHttpsAndLoopback_TheReportIsSentAsItIs()
    {
        JsonElement report = Report();

        Assert.Equal(report.GetRawText(), RecoveryKeyGuard.Apply(report, new Uri("https://dms.example/api/v1/"), NoVariable).GetRawText());
        Assert.Equal(report.GetRawText(), RecoveryKeyGuard.Apply(report, new Uri("http://127.0.0.1:8000/api/v1/"), NoVariable).GetRawText());
    }

    [Fact]
    public void OverPlainHttpToAnotherComputer_TheKeyIsWithheld_AndTheReportSaysWhy()
    {
        JsonElement result = RecoveryKeyGuard.Apply(Report(), Remote, NoVariable);

        Assert.DoesNotContain(Secret, result.GetRawText());
        Assert.Equal(JsonValueKind.Null, result.GetProperty("recovery_key").ValueKind);
        JsonElement warning = Assert.Single(result.GetProperty("errors").EnumerateArray());
        Assert.Equal("recovery_key_withheld", warning.GetProperty("code").GetString());
        Assert.Equal("warning", warning.GetProperty("severity").GetString());
        Assert.Equal(RecoveryKeyGuard.WithheldMessage, warning.GetProperty("message").GetString());
        Assert.Contains("DMS_ALLOW_INSECURE_RECOVERY_KEY", warning.GetProperty("message").GetString());
        // Everything else in the report is untouched.
        Assert.Equal("dms.protection-report.v1", result.GetProperty("schema").GetString());
        Assert.Equal("protected", result.GetProperty("effective_state").GetString());
    }

    [Fact]
    public void TheWarning_IsAddedToTheErrorsThatAreAlreadyThere()
    {
        JsonElement result = RecoveryKeyGuard.Apply(Report(existingWarnings: ["first", "second"]), Remote, NoVariable);

        JsonElement[] errors = result.GetProperty("errors").EnumerateArray().ToArray();
        Assert.Equal(3, errors.Length);
        Assert.Equal("first", errors[0].GetProperty("message").GetString());
        Assert.Equal("second", errors[1].GetProperty("message").GetString());
        Assert.Equal(RecoveryKeyGuard.WithheldMessage, errors[2].GetProperty("message").GetString());
    }

    [Fact]
    public void WithTheOptIn_TheKeyIsSentOverPlainHttp()
    {
        JsonElement report = Report();

        JsonElement result = RecoveryKeyGuard.Apply(report, Remote, name => name == "DMS_ALLOW_INSECURE_RECOVERY_KEY" ? "true" : null);

        Assert.Equal(report.GetRawText(), result.GetRawText());
    }

    [Fact]
    public void AReportWithoutAKey_IsNeverChanged_WhateverTheTransport()
    {
        JsonElement none = Report(withKey: false);
        JsonElement absent = JsonSerializer.SerializeToElement(new { schema = "dms.protection-report.v1", effective_state = "unknown" });

        Assert.Equal(none.GetRawText(), RecoveryKeyGuard.Apply(none, Remote, NoVariable).GetRawText());
        Assert.Equal(absent.GetRawText(), RecoveryKeyGuard.Apply(absent, Remote, NoVariable).GetRawText());
        Assert.Equal(absent.GetRawText(), RecoveryKeyGuard.Apply(absent, null, NoVariable).GetRawText());
    }

    [Fact]
    public void WithoutAnAddress_TheKeyIsWithheld()
    {
        JsonElement result = RecoveryKeyGuard.Apply(Report(), null, NoVariable);

        Assert.DoesNotContain(Secret, result.GetRawText());
    }

    [Fact]
    public void AJobResult_OverPlainHttp_GetsACopyWithoutTheKey_AndTheCallersResultIsLeftAlone()
    {
        var payload = new Dictionary<string, object?> { ["message"] = "ok", ["protection"] = Report() };

        object? sent = RecoveryKeyGuard.ApplyToResult(payload, Remote, NoVariable);

        Assert.NotSame(payload, sent);
        var copy = Assert.IsType<Dictionary<string, object?>>(sent);
        Assert.Equal("ok", copy["message"]);
        Assert.DoesNotContain(Secret, JsonSerializer.Serialize(copy));
        Assert.Contains(Secret, JsonSerializer.Serialize(payload)); // the original still has it (it may be journalled or posted again)
    }

    [Fact]
    public void AJobResult_ThatNeedsNoChange_IsReturnedAsTheSameObject()
    {
        var withKey = new Dictionary<string, object?> { ["protection"] = Report() };
        var withoutKey = new Dictionary<string, object?> { ["protection"] = Report(withKey: false) };
        var withoutReport = new Dictionary<string, object?> { ["message"] = "ok" };
        var notAReport = new Dictionary<string, object?> { ["protection"] = "text" };
        var anonymous = new { message = "ok" };

        Assert.Same(withKey, RecoveryKeyGuard.ApplyToResult(withKey, new Uri("https://dms.example/api/v1/"), NoVariable));
        Assert.Same(withKey, RecoveryKeyGuard.ApplyToResult(withKey, Remote, _ => "true"));
        Assert.Same(withoutKey, RecoveryKeyGuard.ApplyToResult(withoutKey, Remote, NoVariable));
        Assert.Same(withoutReport, RecoveryKeyGuard.ApplyToResult(withoutReport, Remote, NoVariable));
        Assert.Same(notAReport, RecoveryKeyGuard.ApplyToResult(notAReport, Remote, NoVariable));
        Assert.Same(anonymous, RecoveryKeyGuard.ApplyToResult(anonymous, Remote, NoVariable));
        Assert.Null(RecoveryKeyGuard.ApplyToResult(null, Remote, NoVariable));
    }
}

/// <summary>How the agent reads <c>DMS_SIGNATURE_BYPASS</c>: only the word true switches the check off.</summary>
public class SignatureBypassFlagTests
{
    [Theory]
    [InlineData("true", true)]
    [InlineData("TRUE", true)]
    [InlineData("True", true)]
    [InlineData("1", false)]
    [InlineData("yes", false)]
    [InlineData("on", false)]
    [InlineData("false", false)]
    [InlineData("", false)]
    [InlineData(" true", false)]
    [InlineData("true ", false)]
    [InlineData(null, false)]
    public void OnlyTheWordTrue_SwitchesItOn(string? value, bool on)
    {
        Assert.Equal(on, CommandEnvelopeVerifier.ReadFlag(value));
    }
}

/// <summary>The check-in and the job result of an <see cref="ApiClient"/> over different transports.</summary>
[Collection("EnvironmentSerial")]
public sealed class ApiClientRecoveryKeyTests : IDisposable
{
    private const string Secret = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=";
    private readonly string _root = Path.Combine(Path.GetTempPath(), "dms-apiclient-key-tests", Guid.NewGuid().ToString("N"));
    private readonly string? _oldDeviceId = Environment.GetEnvironmentVariable("DMS_DEVICE_ID");
    private readonly string? _oldAllow = Environment.GetEnvironmentVariable(RecoveryKeyGuard.AllowInsecureVariable);
    private readonly StubServer _server = new();

    public ApiClientRecoveryKeyTests()
    {
        Directory.CreateDirectory(Path.Combine(_root, "ProgramData"));
        Directory.CreateDirectory(Path.Combine(_root, "BaseDir"));
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", Guid.NewGuid().ToString());
        Environment.SetEnvironmentVariable(RecoveryKeyGuard.AllowInsecureVariable, null);
    }

    private ApiClient CreateClient(string baseAddress, IProtectionReporter? reporter) => new(new ApiClientOptions
    {
        Bootstrap = AgentBootstrapConfiguration.Load(Path.Combine(_root, "ProgramData"), Path.Combine(_root, "BaseDir")),
        Http = new HttpClient(_server) { BaseAddress = new Uri(baseAddress) },
        Protection = reporter,
        InventoryCollector = _ => Task.FromResult(new Dictionary<string, object?> { ["basic_device_identity"] = new Dictionary<string, object?> { ["serial_number"] = "SN-1" } }),
        RuntimeDiagnosticsCollector = () => new Dictionary<string, object?> { ["uwf_supported"] = false, ["uwf_feature_enabled"] = false },
    });

    private static JsonElement ReportWithKey() => JsonSerializer.SerializeToElement(new Dictionary<string, object?>
    {
        ["schema"] = "dms.protection-report.v1",
        ["source"] = "engine",
        ["effective_state"] = "protected",
        ["recovery_key"] = new { key_id = "key-1", secret_b64 = Secret },
    });

    [Theory]
    [InlineData("https://dms.example/api/v1/", true)]
    [InlineData("http://localhost/api/v1/", true)]
    [InlineData("http://127.0.0.1:8000/api/v1/", true)]
    [InlineData("http://dms.example/api/v1/", false)]
    [InlineData("http://192.168.1.10/api/v1/", false)]
    public async Task TheCheckin_CarriesTheKey_OnlyOverASecureTransport(string baseAddress, bool carriesKey)
    {
        ApiClient client = CreateClient(baseAddress, new FakeReporter { Report = ReportWithKey() });

        await client.CheckinAsync(CancellationToken.None);

        string body = _server.Requests[0].Body;
        Assert.Equal(carriesKey, body.Contains(Secret, StringComparison.Ordinal));
        using JsonDocument document = _server.Body(0);
        JsonElement protection = document.RootElement.GetProperty("protection");
        if (carriesKey)
        {
            Assert.Equal("key-1", protection.GetProperty("recovery_key").GetProperty("key_id").GetString());
        }
        else
        {
            Assert.Equal(JsonValueKind.Null, protection.GetProperty("recovery_key").ValueKind);
            Assert.Contains(protection.GetProperty("errors").EnumerateArray(), e => e.GetProperty("message").GetString()!.Contains("withheld", StringComparison.Ordinal));
        }
    }

    [Fact]
    public async Task WithTheOptIn_TheCheckinCarriesTheKeyOverPlainHttp()
    {
        Environment.SetEnvironmentVariable(RecoveryKeyGuard.AllowInsecureVariable, "true");
        ApiClient client = CreateClient("http://dms.example/api/v1/", new FakeReporter { Report = ReportWithKey() });

        await client.CheckinAsync(CancellationToken.None);

        Assert.Contains(Secret, _server.Requests[0].Body);
    }

    [Theory]
    [InlineData("https://dms.example/api/v1/", true)]
    [InlineData("http://dms.example/api/v1/", false)]
    public async Task TheJobResult_CarriesTheKey_OnlyOverASecureTransport_AndTheCallersResultIsNotChanged(string baseAddress, bool carriesKey)
    {
        ApiClient client = CreateClient(baseAddress, new FakeReporter());
        var result = new Dictionary<string, object?> { ["message"] = "ok", ["protection"] = ReportWithKey() };

        await client.ResultAsync(Guid.NewGuid().ToString(), "success", 0, result, new Dictionary<string, object?>(), CancellationToken.None);

        Assert.Equal(carriesKey, _server.Requests[0].Body.Contains(Secret, StringComparison.Ordinal));
        Assert.Contains(Secret, JsonSerializer.Serialize(result)); // the dictionary the caller holds still has it
        using JsonDocument document = _server.Body(0);
        Assert.Equal("ok", document.RootElement.GetProperty("result_payload").GetProperty("message").GetString());
    }

    [Fact]
    public async Task AKeyThatWasWithheld_IsNotAcknowledged_SoTheEngineKeepsIt()
    {
        using var env = new TestEnv();
        env.Engine.RecoveryKey = new Dms.Freeze.Core.Models.RecoveryKeyReport { KeyId = "key-1", SecretB64 = Secret };
        env.ReportSource = new ScriptedReportSource { Handler = options => env.Engine.BuildReport(options.IncludeRecoveryKey) };
        env.EnginePipeExists = true;
        env.RebuildRuntime();
        // A server that stores what it receives and acknowledges the key only when it got one.
        _server.CheckinResponse = body =>
        {
            using JsonDocument report = JsonDocument.Parse(body);
            JsonElement protection = report.RootElement.GetProperty("protection");
            string? keyId = protection.TryGetProperty("recovery_key", out JsonElement key) && key.ValueKind == JsonValueKind.Object ? key.GetProperty("key_id").GetString() : null;
            return JsonSerializer.Serialize(new { server_time = "2026-11-27T10:00:00Z", commands = Array.Empty<object>(), protection_ack = new { recovery_key_id = keyId, event_ids = Array.Empty<string>() } });
        };
        ApiClient plain = CreateClient("http://dms.example/api/v1/", env.Reports);

        await plain.CheckinAsync(CancellationToken.None);
        await plain.CheckinAsync(CancellationToken.None);

        Assert.Null(env.Engine.AckedKeyId); // never sent, never acknowledged: the engine sends it again when the transport is safe
        Assert.DoesNotContain(Secret, _server.Requests[0].Body);
        Assert.DoesNotContain(Secret, _server.Requests[1].Body);

        ApiClient secure = CreateClient("https://dms.example/api/v1/", env.Reports);
        await secure.CheckinAsync(CancellationToken.None);

        Assert.Contains(Secret, _server.Requests[2].Body);
        Assert.Equal("key-1", env.Engine.AckedKeyId);
        Assert.DoesNotContain(Secret, env.Log.Text);
        Assert.DoesNotContain(Secret, env.AllFileText());
    }

    public void Dispose()
    {
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", _oldDeviceId);
        Environment.SetEnvironmentVariable(RecoveryKeyGuard.AllowInsecureVariable, _oldAllow);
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
