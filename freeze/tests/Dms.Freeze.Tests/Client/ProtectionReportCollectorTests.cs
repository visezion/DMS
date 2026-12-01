using Dms.Freeze.Client;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Reporting;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Client;

/// <summary>An <see cref="IFreezeEngineClient"/> whose only working call is get_status; everything else is a test failure.</summary>
internal sealed class StatusOnlyClient : IFreezeEngineClient
{
    public Func<StatusRequest?, ProtectionReport>? OnStatus { get; set; }

    public Exception? Failure { get; set; }

    public List<StatusRequest?> StatusRequests { get; } = new();

    public Task<ProtectionReport> GetStatusAsync(StatusRequest? request = null, CancellationToken cancellationToken = default)
    {
        StatusRequests.Add(request);
        cancellationToken.ThrowIfCancellationRequested();
        if (Failure is not null)
        {
            throw Failure;
        }

        return Task.FromResult(OnStatus!(request));
    }

    private static Exception Unexpected() => new NotSupportedException("not used by this test");

    public Task<HelloResult> HelloAsync(CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<SetModeResult> SetModeAsync(SetModeRequest request, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<ConfigureResult> ConfigureAsync(ConfigureRequest request, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<BeginMaintenanceResult> BeginMaintenanceAsync(BeginMaintenanceRequest request, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<UpdateMaintenanceResult> UpdateMaintenanceAsync(UpdateMaintenanceRequest request, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<EndMaintenanceResult> EndMaintenanceAsync(EndMaintenanceRequest request, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<GetEventsResult> GetEventsAsync(GetEventsRequest? request = null, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<AckEventsResult> AckEventsAsync(IEnumerable<string> eventIds, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<AckRecoveryKeyResult> AckRecoveryKeyAsync(string keyId, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<RecoveryChallengeResult> RecoveryChallengeAsync(string purpose, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<RecoveryRedeemResult> RecoveryRedeemAsync(RecoveryRedeemRequest request, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<SetLocalPasswordResult> SetLocalPasswordAsync(string passwordHash, string? commandId = null, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<DiagnosticsResult> DiagnosticsAsync(DiagnosticsRequest? request = null, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<DiscardMaintenanceResult> DiscardMaintenanceAsync(DiscardMaintenanceRequest request, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<ScheduleRestartResult> ScheduleRestartAsync(ScheduleRestartRequest request, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<CancelRestartResult> CancelRestartAsync(CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<CommitResult> CommitFileAsync(string path, CancellationToken cancellationToken = default) => throw Unexpected();

    public Task<CommitResult> CommitRegistryAsync(string key, string? value = null, CancellationToken cancellationToken = default) => throw Unexpected();
}

public class ProtectionReportCollectorTests
{
    private const string EngineServiceKey = @"HKLM\SYSTEM\CurrentControlSet\Services\DmsFreeze";

    private sealed class Rig
    {
        public StatusOnlyClient Client { get; } = new();

        public FakeProvider Provider { get; } = new("uwf");

        public FakeRegistry Registry { get; } = FakeRegistry.ForEdition("Enterprise");

        public FakeClock Clock { get; } = new();

        public ProtectionReportCollector Collector =>
            new(Client, new ProtectionProbe([Provider], new FakeSystemInfo(Clock), Registry, new FakePlatform(), Clock));
    }

    private static ProtectionReport EngineReport() => new()
    {
        Source = ReportSource.Engine,
        Engine = new EngineInfo { Installed = true, Reachable = true, Version = "9.9.9", ApiVersion = 1 },
        EffectiveState = EffectiveState.Protected,
        RequestedMode = RequestedMode.Frozen,
    };

    [Fact]
    public async Task The_engines_report_is_used_when_it_answers_and_the_probe_is_never_consulted()
    {
        var rig = new Rig();
        rig.Client.OnStatus = _ => EngineReport();

        ProtectionReport report = await rig.Collector.CollectAsync();

        Assert.Equal(ReportSource.Engine, report.Source);
        Assert.Equal("9.9.9", report.Engine.Version);
        Assert.Equal(0, rig.Provider.ReadCount);
        Assert.Empty(report.Errors);
    }

    [Fact]
    public async Task By_default_the_agent_asks_for_the_recovery_key_and_the_events()
    {
        var rig = new Rig();
        rig.Client.OnStatus = _ => EngineReport();

        await rig.Collector.CollectAsync();

        StatusRequest sent = Assert.Single(rig.Client.StatusRequests)!;
        Assert.True(sent.IncludeRecoveryKey);
        Assert.True(sent.IncludeEvents);
        Assert.Equal(100, sent.MaxEvents);
    }

    [Fact]
    public async Task The_options_decide_what_is_asked_for()
    {
        var rig = new Rig();
        rig.Client.OnStatus = _ => EngineReport();

        await rig.Collector.CollectAsync(new ReportCollectionOptions { IncludeRecoveryKey = false, IncludeEvents = false, MaxEvents = 7 });

        StatusRequest sent = Assert.Single(rig.Client.StatusRequests)!;
        Assert.False(sent.IncludeRecoveryKey);
        Assert.False(sent.IncludeEvents);
        Assert.Equal(7, sent.MaxEvents);
    }

    [Fact]
    public async Task When_the_engine_is_installed_but_unreachable_the_probe_report_carries_an_engine_unavailable_error()
    {
        var rig = new Rig();
        rig.Registry.AddKey(EngineServiceKey);
        rig.Provider.SetFrozenEverywhere();
        rig.Client.Failure = new FreezeEngineUnavailableException("The DMS Freeze engine is not running.", serviceNotRunning: true);

        ProtectionReport report = await rig.Collector.CollectAsync();

        Assert.Equal(ReportSource.AgentProbe, report.Source);
        Assert.True(report.Engine.Installed);
        Assert.False(report.Engine.Reachable);
        ReportError error = Assert.Single(report.Errors, e => e.Code == ErrorCodes.EngineUnavailable);
        Assert.Equal(EventSeverity.Warning, error.Severity);
        Assert.Contains("not running", error.Message, StringComparison.Ordinal);
    }

    [Fact]
    public async Task When_there_is_no_engine_at_all_the_probe_report_has_no_error_about_it()
    {
        var rig = new Rig();
        rig.Client.Failure = new FreezeEngineUnavailableException("not running", serviceNotRunning: true);

        ProtectionReport report = await rig.Collector.CollectAsync();

        Assert.Equal(ReportSource.AgentProbe, report.Source);
        Assert.False(report.Engine.Installed);
        Assert.DoesNotContain(report.Errors, e => e.Code == ErrorCodes.EngineUnavailable);
    }

    [Fact]
    public async Task The_probe_report_is_read_only_and_leaves_the_engine_owned_fields_empty()
    {
        var rig = new Rig();
        rig.Registry.AddKey(EngineServiceKey);
        rig.Provider.SetFrozenEverywhere();
        rig.Client.Failure = new FreezeTimeoutException("slow");

        ProtectionReport report = await rig.Collector.CollectAsync();

        Assert.Empty(rig.Provider.MutatingCalls);
        Assert.Null(report.RequestedMode);
        Assert.Null(report.Pending);
        Assert.Null(report.ThawRestartsRemaining);
        Assert.Null(report.Maintenance);
        Assert.Null(report.RecoveryKey);
        Assert.Empty(report.Events);
        Assert.Equal(EffectiveState.Protected, report.EffectiveState); // what the provider confirms, nothing more
    }

    [Fact]
    public async Task A_probe_that_cannot_tell_reports_unknown_never_unprotected()
    {
        var rig = new Rig();
        rig.Registry.AddKey(EngineServiceKey);
        rig.Provider.ReadFails = true;
        rig.Client.Failure = new FreezeEngineUnavailableException("down");

        ProtectionReport report = await rig.Collector.CollectAsync();

        Assert.Equal(EffectiveState.Unknown, report.EffectiveState);
    }

    [Theory]
    [InlineData(nameof(FreezeProtocolException), ErrorCodes.EngineUnavailable)]
    [InlineData(nameof(FreezeNotElevatedException), ErrorCodes.EngineUnavailable)]
    [InlineData(nameof(FreezeEngineUnavailableException), ErrorCodes.EngineUnavailable)]
    [InlineData(nameof(FreezeTimeoutException), ErrorCodes.Timeout)]
    [InlineData(nameof(FreezeUnsupportedApiVersionException), ErrorCodes.UnsupportedApiVersion)]
    [InlineData(nameof(FreezeApiException), ErrorCodes.InternalError)]
    public async Task Whatever_the_failure_the_agent_still_gets_a_report_and_the_error_code_says_why(string failure, string expectedCode)
    {
        var rig = new Rig();
        rig.Registry.AddKey(EngineServiceKey);
        rig.Client.Failure = failure switch
        {
            nameof(FreezeProtocolException) => new FreezeProtocolException("boom"),
            nameof(FreezeNotElevatedException) => new FreezeNotElevatedException("boom"),
            nameof(FreezeEngineUnavailableException) => new FreezeEngineUnavailableException("boom"),
            nameof(FreezeTimeoutException) => new FreezeTimeoutException("boom"),
            nameof(FreezeUnsupportedApiVersionException) => new FreezeUnsupportedApiVersionException("boom"),
            _ => new FreezeApiException(ErrorCodes.InternalError, "boom"),
        };

        ProtectionReport report = await rig.Collector.CollectAsync();

        Assert.Equal(ReportSource.AgentProbe, report.Source);
        Assert.Contains(report.Errors, e => e.Code == expectedCode);
    }

    [Fact]
    public async Task Cancellation_is_not_swallowed()
    {
        var rig = new Rig();
        rig.Client.OnStatus = _ => EngineReport();
        using var cancellation = new CancellationTokenSource();
        await cancellation.CancelAsync();

        await Assert.ThrowsAnyAsync<OperationCanceledException>(() => rig.Collector.CollectAsync(cancellationToken: cancellation.Token));
    }

    [Fact]
    public void The_default_collector_can_be_constructed_without_touching_the_machine()
    {
        ProtectionReportCollector collector = ProtectionReportCollector.CreateDefault(new FreezeClientOptions { PipeName = "dms-freeze-test-unused" });

        Assert.NotNull(collector);
    }

    [VmFact]
    public async Task Against_a_pipe_that_does_not_exist_the_default_probe_still_produces_a_report_without_changing_anything()
    {
        // The real probe on this machine: read only and bounded. Whatever it finds, it must produce a well formed agent_probe report.
        var collector = new ProtectionReportCollector(
            new FreezeEngineClient(new FreezeClientOptions { PipeName = "dms-freeze-test-" + Guid.NewGuid().ToString("N"), ConnectTimeout = TimeSpan.FromMilliseconds(200) }),
            ProtectionProbe.CreateDefault());

        ProtectionReport report = await collector.CollectAsync(new ReportCollectionOptions { ProbeTimeout = TimeSpan.FromSeconds(60) });

        Assert.Equal(ReportSource.AgentProbe, report.Source);
        Assert.Equal(ProtectionReport.SchemaId, report.Schema);
        Assert.False(report.Engine.Reachable);
        Assert.NotEqual(default, report.CollectedAt);
        Assert.NotEmpty(report.Providers);
    }
}
