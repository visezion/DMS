using System.Text.Json;
using Dms.Agent.Core.Protection;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

public class ProtectionReportServiceTests
{
    private const string Secret = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=";

    private static ProtectionReport Probe(EffectiveState state = EffectiveState.Unsupported, bool installed = false) => new()
    {
        Source = ReportSource.AgentProbe,
        EffectiveState = state,
        Engine = new EngineInfo { Installed = installed, Reachable = false },
    };

    private static ProtectionReportService Service(
        IProtectionReportSource source, FakeClock clock, Func<bool>? pipe = null, FakeEngine? engine = null, CapturingLogger? log = null, TimeSpan? budget = null) =>
        new(
            engine ?? new FakeEngine(clock),
            source,
            log,
            new ProtectionReportServiceOptions
            {
                Clock = () => clock.Now,
                EnginePipeExists = pipe ?? (() => false),
                CollectionBudget = budget ?? TimeSpan.FromSeconds(30),
            });

    [Fact]
    public async Task CheckinReport_IsTheEngineReport_WithRecoveryKeyAndEvents_AndAsksForThem()
    {
        using var env = new TestEnv();
        env.Engine.RecoveryKey = new RecoveryKeyReport { KeyId = "key-1", SecretB64 = Secret };
        env.Engine.Events.Add(new EngineEvent { Id = "11111111-1111-1111-1111-111111111111", Type = "boot_detected", Severity = EventSeverity.Info, OccurredAt = env.Clock.Now });
        var source = new ScriptedReportSource { Handler = _ => env.Engine.BuildReport() };
        var service = Service(source, env.Clock, pipe: () => true);

        JsonElement? json = await service.CollectForCheckinAsync(CancellationToken.None);

        Assert.NotNull(json);
        Assert.Equal("dms.protection-report.v1", json.Value.GetProperty("schema").GetString());
        Assert.Equal("engine", json.Value.GetProperty("source").GetString());
        Assert.Equal("key-1", json.Value.GetProperty("recovery_key").GetProperty("key_id").GetString());
        Assert.Equal(Secret, json.Value.GetProperty("recovery_key").GetProperty("secret_b64").GetString());
        Assert.Equal("boot_detected", json.Value.GetProperty("events")[0].GetProperty("type").GetString());
        ReportCollectionOptions asked = Assert.Single(source.Options);
        Assert.True(asked.IncludeRecoveryKey);
        Assert.True(asked.IncludeEvents);
        Assert.Equal(100, asked.MaxEvents);
    }

    [Fact]
    public async Task ProbeReports_AreCachedForFiveMinutes_WhileTheEnginePipeIsAbsent()
    {
        var clock = new FakeClock();
        var source = new ScriptedReportSource { Handler = _ => Probe() };
        var service = Service(source, clock, pipe: () => false);

        await service.CollectForCheckinAsync(CancellationToken.None);
        clock.Advance(TimeSpan.FromMinutes(4));
        await service.CollectForCheckinAsync(CancellationToken.None);
        Assert.Equal(1, source.Calls); // the slow probe ran once

        clock.Advance(TimeSpan.FromMinutes(2)); // 6 minutes since the probe
        await service.CollectForCheckinAsync(CancellationToken.None);
        Assert.Equal(2, source.Calls);
    }

    [Fact]
    public async Task ACachedProbeReport_IsDroppedAsSoonAsTheEnginePipeAppears()
    {
        var clock = new FakeClock();
        bool pipe = false;
        var source = new ScriptedReportSource { Handler = _ => Probe() };
        var service = Service(source, clock, pipe: () => pipe);

        await service.CollectForCheckinAsync(CancellationToken.None);
        pipe = true; // the engine service came up one minute later
        clock.Advance(TimeSpan.FromMinutes(1));
        await service.CollectForCheckinAsync(CancellationToken.None);

        Assert.Equal(2, source.Calls);
    }

    [Fact]
    public async Task EngineReports_AreNotCached()
    {
        using var env = new TestEnv();
        var source = new ScriptedReportSource { Handler = _ => env.Engine.BuildReport() };
        var service = Service(source, env.Clock, pipe: () => true);

        await service.CollectForCheckinAsync(CancellationToken.None);
        await service.CollectForCheckinAsync(CancellationToken.None);
        await service.CollectForCheckinAsync(CancellationToken.None);

        Assert.Equal(3, source.Calls);
    }

    [Fact]
    public async Task ACachedProbeReport_NeverHoldsARecoveryKey()
    {
        var clock = new FakeClock();
        var source = new ScriptedReportSource
        {
            Handler = _ =>
            {
                ProtectionReport report = Probe();
                report.RecoveryKey = new RecoveryKeyReport { KeyId = "k", SecretB64 = Secret }; // a probe never has one; make sure none is kept even so
                return report;
            },
        };
        var service = Service(source, clock);

        JsonElement? first = await service.CollectForCheckinAsync(CancellationToken.None);
        JsonElement? second = await service.CollectForCheckinAsync(CancellationToken.None);

        Assert.Equal(1, source.Calls);
        Assert.DoesNotContain(Secret, first!.Value.GetRawText());
        Assert.DoesNotContain(Secret, second!.Value.GetRawText());
    }

    [Fact]
    public async Task AProbeThatThrows_NeverBreaksTheCheckin_ItReportsUnknown()
    {
        var clock = new FakeClock();
        var log = new CapturingLogger();
        var source = new ScriptedReportSource { Handler = _ => throw new InvalidOperationException("powershell exploded") };
        var service = Service(source, clock, log: log);

        JsonElement? json = await service.CollectForCheckinAsync(CancellationToken.None);

        Assert.NotNull(json);
        Assert.Equal("unknown", json.Value.GetProperty("effective_state").GetString());
        Assert.Equal("agent_probe", json.Value.GetProperty("source").GetString());
        Assert.Equal("internal_error", json.Value.GetProperty("errors")[0].GetProperty("code").GetString());
        Assert.False(json.Value.TryGetProperty("engine", out _)); // a partial report must not erase what the server knows about the engine
        Assert.False(json.Value.TryGetProperty("requested_mode", out _));
        Assert.Contains("failed", log.Text);
    }

    [Fact]
    public async Task AHungSource_IsBoundedByTheCollectionBudget()
    {
        var clock = new FakeClock();
        var source = new HangingSource();
        var service = Service(source, clock, budget: TimeSpan.FromMilliseconds(100));

        JsonElement? json = await service.CollectForCheckinAsync(CancellationToken.None).WaitAsync(TimeSpan.FromSeconds(10));

        Assert.Equal("unknown", json!.Value.GetProperty("effective_state").GetString());
    }

    [Fact]
    public async Task Cancellation_IsNotSwallowed()
    {
        var clock = new FakeClock();
        using var cts = new CancellationTokenSource();
        var service = Service(new HangingSource(), clock);
        cts.Cancel();

        await Assert.ThrowsAnyAsync<OperationCanceledException>(() => service.CollectForCheckinAsync(cts.Token));
    }

    [Fact]
    public async Task Acknowledgement_IsForwardedToTheEngine_KeyAndEvents()
    {
        using var env = new TestEnv();
        string[] ids = ["11111111-1111-1111-1111-111111111111", "22222222-2222-2222-2222-222222222222", "11111111-1111-1111-1111-111111111111", " "];

        await env.Reports.AcknowledgeAsync(new ProtectionAckDto { RecoveryKeyId = "key-1", EventIds = [.. ids] }, CancellationToken.None);

        Assert.Equal("key-1", env.Engine.AckedKeyId);
        Assert.Equal(["11111111-1111-1111-1111-111111111111", "22222222-2222-2222-2222-222222222222"], env.Engine.AckedEventIds);
    }

    [Fact]
    public async Task Acknowledgement_OfManyEvents_IsSentInChunksOfAtMost1000()
    {
        using var env = new TestEnv();
        string[] ids = Enumerable.Range(0, 2500).Select(_ => Guid.NewGuid().ToString()).ToArray();

        await env.Reports.AcknowledgeAsync(new ProtectionAckDto { EventIds = [.. ids] }, CancellationToken.None);

        Assert.Equal(3, env.Engine.CountCalls("ack_events"));
        Assert.Equal(2500, env.Engine.AckedEventIds.Count);
        Assert.All(env.Engine.Requests.OfType<string[]>(), chunk => Assert.True(chunk.Length <= 1000));
    }

    [Fact]
    public async Task Acknowledgement_WithNothingToAcknowledge_DoesNotCallTheEngine()
    {
        using var env = new TestEnv();

        await env.Reports.AcknowledgeAsync(null, CancellationToken.None);
        await env.Reports.AcknowledgeAsync(new ProtectionAckDto { RecoveryKeyId = null, EventIds = [] }, CancellationToken.None);
        await env.Reports.AcknowledgeAsync(new ProtectionAckDto { RecoveryKeyId = " ", EventIds = null }, CancellationToken.None);

        Assert.Empty(env.Engine.Calls);
    }

    [Fact]
    public async Task Acknowledgement_FailuresNeverEscape_AndTheKeyIdIsTheOnlyThingLogged()
    {
        using var env = new TestEnv();
        env.Engine.RecoveryKey = new RecoveryKeyReport { KeyId = "key-1", SecretB64 = Secret };
        env.Engine.Fail("ack_recovery_key", new FreezeApiException("invalid_request", "key_id is not the current key"));
        env.Engine.Fail("ack_events", new FreezeEngineUnavailableException("engine stopped", serviceNotRunning: true));

        await env.Reports.AcknowledgeAsync(new ProtectionAckDto { RecoveryKeyId = "key-1", EventIds = ["33333333-3333-3333-3333-333333333333"] }, CancellationToken.None);

        Assert.Contains("key-1", env.Log.Text);
        Assert.DoesNotContain(Secret, env.Log.Text);
    }

    [Fact]
    public async Task Snapshot_DescribesTheSession_AndIsCachedUntilItIsStale()
    {
        using var env = new TestEnv();
        var source = new ScriptedReportSource { Handler = _ => env.Engine.BuildReport() };
        var service = Service(source, env.Clock, pipe: () => true, engine: env.Engine);

        ProtectionSnapshot first = await service.GetSnapshotAsync(TimeSpan.FromSeconds(30), CancellationToken.None);
        Assert.True(first.ProtectedInCurrentSession);
        Assert.True(first.ProtectedInNextSession);
        Assert.False(first.MaintenanceActive);
        Assert.Equal(1, source.Calls);

        await service.GetSnapshotAsync(TimeSpan.FromSeconds(30), CancellationToken.None);
        Assert.Equal(1, source.Calls); // fresh enough: no new collection

        env.Clock.Advance(TimeSpan.FromSeconds(31));
        await service.GetSnapshotAsync(TimeSpan.FromSeconds(30), CancellationToken.None);
        Assert.Equal(2, source.Calls); // stale: refreshed

        await service.GetSnapshotAsync(TimeSpan.Zero, CancellationToken.None);
        Assert.Equal(3, source.Calls); // "now" always refreshes an engine report
    }

    [Fact]
    public async Task Snapshot_IsPrimedByACheckinReport_SoAJobDoesNotRunTheCollectionAgain()
    {
        using var env = new TestEnv();
        var source = new ScriptedReportSource { Handler = _ => env.Engine.BuildReport() };
        var service = Service(source, env.Clock, pipe: () => true, engine: env.Engine);

        await service.CollectForCheckinAsync(CancellationToken.None);
        env.Clock.Advance(TimeSpan.FromSeconds(5));
        await service.GetSnapshotAsync(TimeSpan.FromSeconds(30), CancellationToken.None);

        Assert.Equal(1, source.Calls);
    }

    [Fact]
    public async Task Snapshot_OfAProbe_MayBeAsOldAsTheProbeCache_BecauseTheProbeIsSlow()
    {
        var clock = new FakeClock();
        var source = new ScriptedReportSource { Handler = _ => Probe(EffectiveState.Unprotected) };
        var service = Service(source, clock, pipe: () => false);

        await service.GetSnapshotAsync(TimeSpan.FromSeconds(30), CancellationToken.None);
        clock.Advance(TimeSpan.FromMinutes(3));
        ProtectionSnapshot again = await service.GetSnapshotAsync(TimeSpan.FromSeconds(30), CancellationToken.None);

        Assert.Equal(1, source.Calls);
        Assert.Equal(EffectiveState.Unprotected, again.EffectiveState);
        Assert.False(again.ProtectedInCurrentSession);
    }

    [Fact]
    public async Task Snapshot_WhenNothingCanBeCollected_IsUndeterminedNeverProtected()
    {
        var clock = new FakeClock();
        var service = Service(new ScriptedReportSource { Handler = _ => throw new InvalidOperationException("nope") }, clock);

        ProtectionSnapshot snapshot = await service.GetSnapshotAsync(TimeSpan.Zero, CancellationToken.None);

        Assert.True(snapshot.Undetermined);
        Assert.False(snapshot.ProtectedInCurrentSession);
    }

    [Theory]
    [InlineData(EffectiveState.Protected, true, null)]
    [InlineData(EffectiveState.Partial, true, null)]
    [InlineData(EffectiveState.Maintenance, false, null)]
    [InlineData(EffectiveState.Unprotected, false, null)]
    [InlineData(EffectiveState.Unsupported, false, null)]
    [InlineData(EffectiveState.Unknown, false, null)]
    [InlineData(EffectiveState.Error, false, null)]
    [InlineData(EffectiveState.Error, true, true)] // an engine error but a volume the provider confirmed as protected
    public void Snapshot_ProtectedInCurrentSession_NeedsPositiveEvidence(EffectiveState state, bool expected, bool? volumeProtected)
    {
        var report = new ProtectionReport { EffectiveState = state, Source = ReportSource.Engine };
        if (volumeProtected is not null)
        {
            report.Volumes.Add(new VolumeReport { Volume = "C:", ProtectedCurrent = volumeProtected });
        }

        ProtectionSnapshot snapshot = ProtectionSnapshot.From(report, DateTimeOffset.UtcNow);

        Assert.Equal(expected, snapshot.ProtectedInCurrentSession);
        Assert.Equal(state == EffectiveState.Maintenance, snapshot.MaintenanceActive);
    }

    [Fact]
    public void Redactor_MasksTheSecretFields_ButLeavesOtherTextAlone()
    {
        string json = $"{{\"recovery_key\":{{\"key_id\":\"key-1\",\"secret_b64\":\"{Secret}\"}},\"password_hash\":\"pbkdf2-sha256$1$a$b\"}}";

        string clean = ProtectionLogRedactor.Sanitize(json);

        Assert.DoesNotContain(Secret, clean);
        Assert.DoesNotContain("pbkdf2-sha256", clean);
        Assert.Contains("key-1", clean);
        Assert.Contains("\"secret_b64\":\"[redacted]\"", clean);
        Assert.Equal("nothing secret here", ProtectionLogRedactor.Sanitize("nothing secret here"));
        Assert.Equal($"secret_b64={ProtectionLogRedactor.Mask} next", ProtectionLogRedactor.Sanitize($"secret_b64={Secret} next"));
    }

    private sealed class HangingSource : IProtectionReportSource
    {
        public async Task<ProtectionReport> CollectAsync(ReportCollectionOptions options, CancellationToken cancellationToken)
        {
            await Task.Delay(Timeout.Infinite, cancellationToken);
            throw new InvalidOperationException("unreachable");
        }
    }
}
