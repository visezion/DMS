using Dms.Freeze.Client;
using Dms.Freeze.Console;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Tests.Cli;

/// <summary>A scripted terminal: captures output, serves queued stdin lines and queued hidden prompts.</summary>
internal sealed class FakeConsoleIo : IConsoleIo
{
    private readonly Queue<string?> _lines = new();
    private readonly Queue<string?> _secrets = new();

    public StringWriter OutWriter { get; } = new();

    public StringWriter ErrorWriter { get; } = new();

    public TextWriter Out => OutWriter;

    public TextWriter Error => ErrorWriter;

    public bool IsInputRedirected { get; set; }

    public List<string> Prompts { get; } = new();

    public int LinesRead { get; private set; }

    public string Output => OutWriter.ToString();

    public string Errors => ErrorWriter.ToString();

    public FakeConsoleIo WithStdin(params string?[] lines)
    {
        IsInputRedirected = true;
        foreach (string? line in lines)
        {
            _lines.Enqueue(line);
        }

        return this;
    }

    public FakeConsoleIo WithSecrets(params string?[] secrets)
    {
        foreach (string? secret in secrets)
        {
            _secrets.Enqueue(secret);
        }

        return this;
    }

    public string? ReadLine()
    {
        LinesRead++;
        return _lines.Count > 0 ? _lines.Dequeue() : null;
    }

    public string? ReadSecret(string prompt)
    {
        Prompts.Add(prompt);
        return _secrets.Count > 0 ? _secrets.Dequeue() : null;
    }
}

/// <summary>
/// An engine client that records every request and answers from scripted results. Every call can be made to fail with a chosen
/// exception, either for all operations or for one.
/// </summary>
internal sealed class RecordingClient : IFreezeEngineClient
{
    public List<(string Op, object? Request)> Calls { get; } = new();

    public HelloResult HelloResult { get; set; } = new()
    {
        Name = "dms-freeze-engine",
        Version = "0.1.0-test",
        InstallId = "install-1",
        OperatingMode = "standalone",
        Operations = ["hello", "get_status"],
        SupportedModes = ["frozen", "thawed"],
        MaxRequestBytes = 1024 * 1024,
        PasswordConfigured = false,
    };

    public ProtectionReport Report { get; set; } = new()
    {
        CollectedAt = new DateTimeOffset(2026, 11, 27, 10, 0, 0, TimeSpan.Zero),
        Engine = new EngineInfo { Installed = true, Reachable = true, Version = "0.1.0-test", ApiVersion = 1, InstallId = "install-1", OperatingMode = "standalone" },
        ActiveProvider = "uwf",
        RequestedMode = RequestedMode.Frozen,
        EffectiveState = EffectiveState.Protected,
        Volumes = [new VolumeReport { Volume = "C:", ProtectedCurrent = true, ProtectedNext = true }],
        Overlay = new OverlayReport { Type = "ram", MaxSizeMb = 1024, UsedMb = 12.5, Status = OverlayStatus.Normal },
    };

    public SetModeResult SetModeResult { get; set; } = new() { Accepted = true, RequestedMode = RequestedMode.Frozen, NextSessionVerified = true, RestartRequired = true };

    public Exception? FailWith { get; set; }

    public Dictionary<string, Exception> FailOn { get; } = new();

    public List<EventListItem> Events { get; } = new();

    public RecoveryRedeemResult RedeemResult { get; set; } = new() { Purpose = "thaw_next_restart", Effect = "thawed_for_1_restart", RequestedMode = RequestedMode.ThawedRestarts, NextSessionVerified = true, RestartRequired = true };

    public T Last<T>(string op) => (T)Calls.Last(c => c.Op == op).Request!;

    public int Count(string op) => Calls.Count(c => c.Op == op);

    private Task<T> Run<T>(string op, object? request, Func<T> result)
    {
        Calls.Add((op, request));
        if (FailOn.TryGetValue(op, out Exception? specific))
        {
            throw specific;
        }

        if (FailWith is not null)
        {
            throw FailWith;
        }

        return Task.FromResult(result());
    }

    public Task<HelloResult> HelloAsync(CancellationToken cancellationToken = default) => Run("hello", null, () => HelloResult);

    public Task<ProtectionReport> GetStatusAsync(StatusRequest? request = null, CancellationToken cancellationToken = default) =>
        Run("get_status", request, () => Report);

    public Task<SetModeResult> SetModeAsync(SetModeRequest request, CancellationToken cancellationToken = default) =>
        Run("set_mode", request, () => SetModeResult);

    public Task<ConfigureResult> ConfigureAsync(ConfigureRequest request, CancellationToken cancellationToken = default) =>
        Run("configure", request, () => new ConfigureResult());

    public Task<BeginMaintenanceResult> BeginMaintenanceAsync(BeginMaintenanceRequest request, CancellationToken cancellationToken = default) =>
        Run("begin_maintenance", request, () => new BeginMaintenanceResult
        {
            Maintenance = new MaintenanceReport { Id = "maint-1", DeadlineAt = new DateTimeOffset(2026, 11, 27, 12, 0, 0, TimeSpan.Zero) },
            RestartRequired = true,
        });

    public Task<UpdateMaintenanceResult> UpdateMaintenanceAsync(UpdateMaintenanceRequest request, CancellationToken cancellationToken = default) =>
        Run("update_maintenance", request, () => new UpdateMaintenanceResult());

    public Task<EndMaintenanceResult> EndMaintenanceAsync(EndMaintenanceRequest request, CancellationToken cancellationToken = default) =>
        Run("end_maintenance", request, () => new EndMaintenanceResult { MaintenanceId = "maint-1", RequestedMode = RequestedMode.Frozen, RestartRequired = true });

    public Task<DiscardMaintenanceResult> DiscardMaintenanceAsync(DiscardMaintenanceRequest request, CancellationToken cancellationToken = default) =>
        Run("discard_maintenance", request, () => new DiscardMaintenanceResult { MaintenanceId = "maint-1", RequestedMode = RequestedMode.Frozen, RestartRequired = true });

    public Task<GetEventsResult> GetEventsAsync(GetEventsRequest? request = null, CancellationToken cancellationToken = default) =>
        Run("get_events", request, () => new GetEventsResult { Events = Events, UnackedCount = Events.Count });

    public Task<AckEventsResult> AckEventsAsync(IEnumerable<string> eventIds, CancellationToken cancellationToken = default) =>
        Run("ack_events", eventIds.ToList(), () => new AckEventsResult());

    public Task<AckRecoveryKeyResult> AckRecoveryKeyAsync(string keyId, CancellationToken cancellationToken = default) =>
        Run("ack_recovery_key", keyId, () => new AckRecoveryKeyResult { Acknowledged = true });

    public Task<RecoveryChallengeResult> RecoveryChallengeAsync(string purpose, CancellationToken cancellationToken = default) =>
        Run("recovery_challenge", purpose, () => new RecoveryChallengeResult
        {
            Challenge = "123-456-789",
            Purpose = purpose,
            ExpiresAt = new DateTimeOffset(2026, 11, 28, 10, 0, 0, TimeSpan.Zero),
        });

    public Task<RecoveryRedeemResult> RecoveryRedeemAsync(RecoveryRedeemRequest request, CancellationToken cancellationToken = default) =>
        Run("recovery_redeem", request, () => RedeemResult);

    public Task<SetLocalPasswordResult> SetLocalPasswordAsync(string passwordHash, string? commandId = null, CancellationToken cancellationToken = default) =>
        Run("set_local_password", passwordHash, () => new SetLocalPasswordResult());

    public Task<DiagnosticsResult> DiagnosticsAsync(DiagnosticsRequest? request = null, CancellationToken cancellationToken = default) =>
        Run("diagnostics", request, () => new DiagnosticsResult
        {
            Preflight = [PreflightCheck.Pass("provider", "UWF is available"), PreflightCheck.Warn("uwf_side_effects", "SuperFetch is on"), PreflightCheck.Fail("state_durability", "not durable")],
            EngineLogTail = ["line one", "line two"],
        });

    public Task<ScheduleRestartResult> ScheduleRestartAsync(ScheduleRestartRequest request, CancellationToken cancellationToken = default) =>
        Run("schedule_restart", request, () => new ScheduleRestartResult { Restart = new RestartOutcome { Requested = request.When, Scheduled = true, DelaySeconds = request.DelaySeconds, Via = "shutdown" } });

    public Task<CancelRestartResult> CancelRestartAsync(CancellationToken cancellationToken = default) =>
        Run("cancel_restart", null, () => new CancelRestartResult { Cancelled = true });

    public Task<CommitResult> CommitFileAsync(string path, CancellationToken cancellationToken = default) =>
        Run("commit_file", path, () => new CommitResult { Target = path });

    public Task<CommitResult> CommitRegistryAsync(string key, string? value = null, CancellationToken cancellationToken = default) =>
        Run("commit_registry", key, () => new CommitResult { Target = key });
}
