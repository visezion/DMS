using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Freeze.Client;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

internal static class HandlerRun
{
    public static async Task<(string Status, int Exit, JsonElement Result)> RunAsync(IJobHandler handler, object payload, string? commandId = null, CancellationToken ct = default)
    {
        (string status, int exit, object? result) = await handler.ExecuteAsync(Envelopes.Make(handler.JobType, payload, commandId), ct);
        return (status, exit, JsonSerializer.SerializeToElement(result));
    }

    public static string? Str(this JsonElement element, string name) =>
        element.TryGetProperty(name, out JsonElement value) && value.ValueKind == JsonValueKind.String ? value.GetString() : null;

    public static bool Has(this JsonElement element, string name) => element.TryGetProperty(name, out _);
}

public class EngineHandlerTests
{
    public static IEnumerable<object[]> EngineFailures() =>
    [
        [new FreezeApiException("state_conflict", "Not now."), "state_conflict"],
        [new FreezeApiException("maintenance_active", "A maintenance session is active."), "maintenance_active"],
        [new FreezeApiException("exclusion_denied", "Denied."), "exclusion_denied"],
        [new FreezeApiException("provider_unavailable", "No provider."), "provider_unavailable"],
        [new FreezeApiException("edition_unsupported", "Windows Pro."), "edition_unsupported"],
        [new FreezeApiException("verification_failed", "Could not read back."), "verification_failed"],
        [new FreezeApiException("invalid_request", "thawed_locked is not supported in this build."), "invalid_request"],
        [new FreezeTimeoutException("The call timed out."), "timeout"],
        [new FreezeEngineUnavailableException("The engine is not running.", serviceNotRunning: true), "engine_unavailable"],
        [new FreezeNotElevatedException("Access denied."), "not_elevated"],
        [new FreezeUnauthorizedException("A password is required.", new Dictionary<string, object?> { ["password_required"] = true }), "unauthorized"],
        [new FreezeUnsupportedApiVersionException("Version 2."), "unsupported_api_version"],
        [new FreezeProtocolException("Garbled answer."), "internal_error"],
        [new InvalidOperationException("unexpected"), "internal_error"],
    ];

    [Fact]
    public async Task SetMode_Frozen_PassesRequestAndReturnsVerifiedResultWithReport()
    {
        using var env = new TestEnv();
        string commandId = Envelopes.NewId();

        var run = await HandlerRun.RunAsync(
            new ProtectionSetModeHandler(env.Runtime),
            new { mode = "frozen", restart = new { when = "now", delay_seconds = 90, message = "Restarting for protection" }, reason = "Lab refresh", command_id = commandId });

        Assert.Equal("success", run.Status);
        Assert.Equal(0, run.Exit);
        var request = Assert.IsType<SetModeRequest>(Assert.Single(env.Engine.Requests, r => r is SetModeRequest));
        Assert.Equal(RequestedMode.Frozen, request.Mode);
        Assert.Equal(commandId, request.CommandId);
        Assert.Equal("Lab refresh", request.Reason);
        Assert.Equal(RestartWhen.Now, request.Restart!.When);
        Assert.Equal(90, request.Restart.DelaySeconds);
        Assert.Equal("frozen", run.Result.Str("requested_mode"));
        Assert.True(run.Result.GetProperty("next_session_verified").GetBoolean());
        Assert.True(run.Result.GetProperty("restart").GetProperty("scheduled").GetBoolean());
        Assert.Equal("now", run.Result.GetProperty("restart").Str("requested"));

        // Every protection result carries the post-operation report (contract section 4).
        JsonElement protection = run.Result.GetProperty("protection");
        Assert.Equal("dms.protection-report.v1", protection.Str("schema"));
        Assert.Equal("engine", protection.Str("source"));
        Assert.Equal("protected", protection.Str("effective_state"));
    }

    [Fact]
    public async Task SetMode_ThawedRestarts_NeedsACountAndForwardsIt()
    {
        using var env = new TestEnv();
        var handler = new ProtectionSetModeHandler(env.Runtime);

        var missing = await HandlerRun.RunAsync(handler, new { mode = "thawed_restarts" });
        Assert.Equal("failed", missing.Status);
        Assert.Equal("invalid_request", missing.Result.Str("error_code"));
        Assert.Equal(0, env.Engine.CountCalls("set_mode"));

        var outOfRange = await HandlerRun.RunAsync(handler, new { mode = "thawed_restarts", restarts = 51 });
        Assert.Equal("invalid_request", outOfRange.Result.Str("error_code"));

        var unexpected = await HandlerRun.RunAsync(handler, new { mode = "thawed", restarts = 2 });
        Assert.Equal("invalid_request", unexpected.Result.Str("error_code"));

        var ok = await HandlerRun.RunAsync(handler, new { mode = "thawed_restarts", restarts = 3 });
        Assert.Equal("success", ok.Status);
        Assert.Equal(3, ((SetModeRequest)env.Engine.Requests.Last(r => r is SetModeRequest)!).Restarts);
        Assert.Equal(3, ok.Result.GetProperty("thaw_restarts_remaining").GetInt32());
    }

    [Theory]
    [InlineData("maintenance")]
    [InlineData("emergency_recovery")]
    [InlineData("bogus")]
    public async Task SetMode_RejectsModesThatAreNotInThePayloadContract(string mode)
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(new ProtectionSetModeHandler(env.Runtime), new { mode });

        Assert.Equal("failed", run.Status);
        Assert.Equal("invalid_request", run.Result.Str("error_code"));
        Assert.Equal(0, env.Engine.CountCalls("set_mode"));
    }

    [Theory]
    [InlineData("thawed_locked")]
    [InlineData("audit_only")]
    public async Task SetMode_UnsupportedModes_AreReportedTruthfullyNeverAsSuccess(string mode)
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(new ProtectionSetModeHandler(env.Runtime), new { mode, command_id = Envelopes.NewId() });

        Assert.Equal("failed", run.Status);
        Assert.Equal("invalid_request", run.Result.Str("error_code"));
        Assert.Contains("not supported in this build", run.Result.Str("message"));
        Assert.Equal(1, env.Engine.CountCalls("set_mode")); // passed through to the engine, which refused it
        Assert.True(run.Result.Has("protection"));
    }

    [Fact]
    public async Task SetMode_RepeatedCommandId_ReturnsTheOriginalOutcomeAndRunsOnce()
    {
        using var env = new TestEnv();
        var handler = new ProtectionSetModeHandler(env.Runtime);
        string commandId = Envelopes.NewId();
        object payload = new { mode = "thawed", command_id = commandId };

        var first = await HandlerRun.RunAsync(handler, payload);
        var second = await HandlerRun.RunAsync(handler, payload);

        Assert.Equal("success", first.Status);
        Assert.Equal("success", second.Status);
        Assert.False(first.Result.Has("replayed"));
        Assert.True(second.Result.GetProperty("replayed").GetBoolean());
        Assert.Equal("thawed", second.Result.Str("requested_mode"));
        Assert.Equal(2, env.Engine.CountCalls("set_mode")); // asked twice ...
        Assert.Equal(RequestedMode.Thawed, env.Engine.RequestedMode); // ... applied once (the engine's replay cache answered the second)
    }

    [Theory]
    [MemberData(nameof(EngineFailures))]
    public async Task SetMode_EngineErrors_MapToTheSharedErrorCode(Exception failure, string expectedCode)
    {
        using var env = new TestEnv();
        env.Engine.Fail("set_mode", failure);

        var run = await HandlerRun.RunAsync(new ProtectionSetModeHandler(env.Runtime), new { mode = "frozen", command_id = Envelopes.NewId() });

        Assert.Equal("failed", run.Status);
        Assert.Equal(1, run.Exit);
        Assert.Equal(expectedCode, run.Result.Str("error_code"));
        Assert.False(string.IsNullOrWhiteSpace(run.Result.Str("message")));
        Assert.True(run.Result.Has("protection")); // the report is still attached on failure
    }

    [Fact]
    public async Task SetMode_RestartRequiredError_FlagsTheRestart()
    {
        using var env = new TestEnv();
        env.Engine.Fail("set_mode", new FreezeApiException("restart_required", "Windows needs a restart."));

        var run = await HandlerRun.RunAsync(new ProtectionSetModeHandler(env.Runtime), new { mode = "frozen" });

        Assert.Equal("restart_required", run.Result.Str("error_code"));
        Assert.True(run.Result.GetProperty("restart_required").GetBoolean());
    }

    [Fact]
    public async Task SetMode_WhenTheNextSessionWasNotVerified_FailsWithVerificationFailed()
    {
        using var env = new TestEnv();
        env.Engine.SetModeOverride = request => new SetModeResult { Accepted = true, RequestedMode = request.Mode, NextSessionVerified = false };

        var run = await HandlerRun.RunAsync(new ProtectionSetModeHandler(env.Runtime), new { mode = "frozen" });

        Assert.Equal("failed", run.Status);
        Assert.Equal("verification_failed", run.Result.Str("error_code"));
    }

    [Fact]
    public async Task SetMode_WhenTheRestartCouldNotBeScheduled_SucceedsWithAWarning()
    {
        using var env = new TestEnv();
        env.Engine.RestartSchedulable = false;

        var run = await HandlerRun.RunAsync(new ProtectionSetModeHandler(env.Runtime), new { mode = "frozen", restart = new { when = "now", delay_seconds = 0 } });

        Assert.Equal("success", run.Status);
        Assert.False(run.Result.GetProperty("restart").GetProperty("scheduled").GetBoolean());
        Assert.Contains("restart_loop_guard", run.Result.GetProperty("warnings")[0].GetString());
    }

    [Fact]
    public async Task Configure_ForwardsTheConfigurationAndNeverAllowsRecoveringCorruptState()
    {
        using var env = new TestEnv();
        string commandId = Envelopes.NewId();

        var run = await HandlerRun.RunAsync(
            new ProtectionConfigureHandler(env.Runtime),
            new
            {
                provider = "auto",
                volumes = new[] { new { volume = "C:", protect = true } },
                overlay = new { type = "disk", max_size_mb = 4096, warning_threshold_mb = 3072, critical_threshold_mb = 3584 },
                exclusion_presets = new[] { "dms_agent_state", "domain_trust" },
                disable_fast_startup = true,
                restart = new { when = "none", delay_seconds = 0, message = "" },
                recover_from_corrupt_state = true,
                command_id = commandId,
            });

        Assert.Equal("success", run.Status);
        var request = Assert.IsType<ConfigureRequest>(Assert.Single(env.Engine.Requests, r => r is ConfigureRequest));
        Assert.Equal("auto", request.Provider);
        Assert.Equal("C:", Assert.Single(request.Volumes).Volume);
        Assert.Equal(OverlayType.Disk, request.Overlay!.Type);
        Assert.Equal(4096, request.Overlay.MaxSizeMb);
        Assert.Equal(["dms_agent_state", "domain_trust"], request.ExclusionPresets);
        Assert.True(request.DisableFastStartup);
        Assert.Equal(commandId, request.CommandId);
        Assert.False(request.RecoverFromCorruptState);
        Assert.Equal("uwf", run.Result.Str("provider"));
        Assert.True(run.Result.GetProperty("next_session_verified").GetBoolean());
        Assert.True(run.Result.Has("protection"));
    }

    [Fact]
    public async Task Configure_MapsEngineErrorsAndRejectsAMalformedConfiguration()
    {
        using var env = new TestEnv();
        var handler = new ProtectionConfigureHandler(env.Runtime);

        env.Engine.Fail("configure", new FreezeApiException("exclusion_denied", "Exclusions inside C:\\Windows are not allowed.", new Dictionary<string, object?> { ["rule"] = "windows" }));
        var denied = await HandlerRun.RunAsync(handler, new { provider = "auto", file_exclusions = new[] { "C:\\Windows" } });
        Assert.Equal("failed", denied.Status);
        Assert.Equal("exclusion_denied", denied.Result.Str("error_code"));
        Assert.Equal("windows", denied.Result.GetProperty("error_details").Str("rule"));

        env.Engine.OpFailures.Clear();
        var invalid = await HandlerRun.RunAsync(handler, new { provider = "auto", initial_mode = "no_such_mode" });
        Assert.Equal("invalid_request", invalid.Result.Str("error_code"));
        Assert.Equal(1, env.Engine.CountCalls("configure")); // the malformed one never reached the engine
    }

    [Fact]
    public async Task Configure_RepeatedCommandId_IsReplayed()
    {
        using var env = new TestEnv();
        var handler = new ProtectionConfigureHandler(env.Runtime);
        object payload = new { provider = "auto", volumes = new[] { new { volume = "C:", protect = true } }, command_id = Envelopes.NewId() };

        await HandlerRun.RunAsync(handler, payload);
        var second = await HandlerRun.RunAsync(handler, payload);

        Assert.Equal("success", second.Status);
        Assert.True(second.Result.GetProperty("replayed").GetBoolean());
    }

    [Fact]
    public async Task Status_SucceedsOnlyWhenTheEngineAnswered_AndCarriesTheReport()
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(new ProtectionStatusHandler(env.Runtime), new { command_id = Envelopes.NewId() });

        Assert.Equal("success", run.Status);
        Assert.Equal("engine", run.Result.GetProperty("protection").Str("source"));
        Assert.Contains("protected", run.Result.Str("message"));
    }

    [Fact]
    public async Task Status_WhenTheEngineIsNotInstalled_FailsWithEngineUnavailableButStillCarriesTheProbeReport()
    {
        using var env = new TestEnv(e =>
        {
            e.Engine.Installed = false;
            e.ReportSource = new ScriptedReportSource
            {
                Handler = _ => new ProtectionReport
                {
                    Source = ReportSource.AgentProbe,
                    EffectiveState = EffectiveState.Unsupported,
                    Engine = new EngineInfo { Installed = false, Reachable = false },
                },
            };
        });

        var run = await HandlerRun.RunAsync(new ProtectionStatusHandler(env.Runtime), new { });

        Assert.Equal("failed", run.Status);
        Assert.Equal("engine_unavailable", run.Result.Str("error_code"));
        Assert.Contains("not installed", run.Result.Str("message"));
        Assert.Equal("agent_probe", run.Result.GetProperty("protection").Str("source"));
    }

    [Fact]
    public async Task Status_WhenTheEngineIsInstalledButDoesNotAnswer_SaysSo()
    {
        using var env = new TestEnv(e => e.ReportSource = new ScriptedReportSource
        {
            Handler = _ => new ProtectionReport
            {
                Source = ReportSource.AgentProbe,
                Engine = new EngineInfo { Installed = true, Reachable = false },
            },
        });

        var run = await HandlerRun.RunAsync(new ProtectionStatusHandler(env.Runtime), new { });

        Assert.Equal("engine_unavailable", run.Result.Str("error_code"));
        Assert.Contains("did not answer", run.Result.Str("message"));
    }

    [Fact]
    public async Task Diagnostics_ReturnsPreflightEventsAndLogTail_AndClampsTheLimits()
    {
        using var env = new TestEnv();
        env.Engine.Events.Add(new EngineEvent { Id = "11111111-1111-1111-1111-111111111111", Type = "boot_detected", Severity = EventSeverity.Info, OccurredAt = env.Clock.Now });

        var run = await HandlerRun.RunAsync(new ProtectionDiagnosticsHandler(env.Runtime), new { include_events = true, max_events = 5000 });

        Assert.Equal("success", run.Status);
        Assert.Equal("windows", run.Result.GetProperty("preflight")[0].Str("check"));
        Assert.Equal("pass", run.Result.GetProperty("preflight")[0].Str("status"));
        Assert.Equal("warn", run.Result.GetProperty("preflight")[1].Str("status"));
        Assert.Equal("boot_detected", run.Result.GetProperty("events")[0].Str("type"));
        Assert.Contains("engine started", run.Result.GetProperty("engine_log_tail")[0].GetString());
        var request = (DiagnosticsRequest)env.Engine.Requests.Last(r => r is DiagnosticsRequest)!;
        Assert.Equal(1000, request.MaxEvents);
        Assert.True(run.Result.Has("protection"));
    }

    [Fact]
    public async Task Diagnostics_DefaultsAndEngineErrors()
    {
        using var env = new TestEnv();
        var handler = new ProtectionDiagnosticsHandler(env.Runtime);

        await HandlerRun.RunAsync(handler, new { });
        var defaults = (DiagnosticsRequest)env.Engine.Requests.Last(r => r is DiagnosticsRequest)!;
        Assert.True(defaults.IncludeEvents);
        Assert.Equal(200, defaults.MaxEvents);

        env.Engine.Fail("diagnostics", new FreezeEngineUnavailableException("not running", serviceNotRunning: true));
        var failed = await HandlerRun.RunAsync(handler, new { });
        Assert.Equal("failed", failed.Status);
        Assert.Equal("engine_unavailable", failed.Result.Str("error_code"));
    }

    [Fact]
    public async Task SetLocalPassword_PassesTheHashToTheEngine_AndNeverEchoesOrLogsIt()
    {
        using var env = new TestEnv();
        const string hash = "pbkdf2-sha256$600000$c2FsdHNhbHRzYWx0c2FsdA==$aGFzaGhhc2hoYXNoaGFzaGhhc2hoYXNoaGFzaGhhc2g=";
        string commandId = Envelopes.NewId();

        var run = await HandlerRun.RunAsync(new ProtectionSetLocalPasswordHandler(env.Runtime), new { password_hash = hash, command_id = commandId });

        Assert.Equal("success", run.Status);
        Assert.True(run.Result.GetProperty("configured").GetBoolean());
        Assert.Equal(hash, Assert.Single(env.Engine.Requests, r => r is string s && s == hash));
        Assert.DoesNotContain(hash, run.Result.GetRawText());
        Assert.DoesNotContain(hash, env.Log.Text);
        Assert.DoesNotContain("c2FsdHNhbHRzYWx0c2FsdA==", env.AllFileText());
    }

    [Fact]
    public async Task SetLocalPassword_ValidatesTheFormat_AndIsIdempotent()
    {
        using var env = new TestEnv();
        var handler = new ProtectionSetLocalPasswordHandler(env.Runtime);

        var bad = await HandlerRun.RunAsync(handler, new { password_hash = "plaintext-password" });
        Assert.Equal("invalid_request", bad.Result.Str("error_code"));
        Assert.Equal(0, env.Engine.CountCalls("set_local_password"));
        Assert.DoesNotContain("plaintext-password", bad.Result.GetRawText());

        object payload = new { password_hash = "pbkdf2-sha256$600000$c2FsdA==$aGFzaA==", command_id = Envelopes.NewId() };
        await HandlerRun.RunAsync(handler, payload);
        var second = await HandlerRun.RunAsync(handler, payload);
        Assert.True(second.Result.GetProperty("replayed").GetBoolean());

        env.Engine.Fail("set_local_password", new FreezeApiException("invalid_request", "iterations too low"));
        var refused = await HandlerRun.RunAsync(handler, new { password_hash = "pbkdf2-sha256$1000$c2FsdA==$aGFzaA==", command_id = Envelopes.NewId() });
        Assert.Equal("invalid_request", refused.Result.Str("error_code"));
    }

    [Fact]
    public async Task EveryProtectionHandler_ReportsAMissingPayloadAsInvalidRequest()
    {
        using var env = new TestEnv();
        IJobHandler[] handlers =
        [
            new ProtectionSetModeHandler(env.Runtime),
            new ProtectionSetLocalPasswordHandler(env.Runtime),
            new NotifyUsersHandler(env.Runtime),
            new PowerActionHandler(env.Runtime),
            new WakeOnLanHandler(env.Runtime),
            new ProtectionEngineInstallHandler(env.Runtime),
        ];

        foreach (IJobHandler handler in handlers)
        {
            var run = await HandlerRun.RunAsync(handler, new { });
            Assert.Equal("failed", run.Status);
            Assert.Equal("invalid_request", run.Result.Str("error_code"));
        }
    }
}
