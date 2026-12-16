using Dms.Freeze.Client;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;

namespace Dms.Agent.Tests.Protection;

/// <summary>A clock the tests move by hand.</summary>
public sealed class FakeClock
{
    public DateTimeOffset Now { get; set; } = new(2026, 11, 27, 10, 0, 0, TimeSpan.Zero);

    public void Advance(TimeSpan by) => Now += by;
}

/// <summary>The maintenance session of the simulated engine.</summary>
public sealed class FakeSession
{
    public string Id { get; set; } = string.Empty;
    public MaintenancePhase Phase { get; set; }
    public DateTimeOffset StartedAt { get; set; }
    public DateTimeOffset DeadlineAt { get; set; }
    public int TasksTotal { get; set; }
    public int TasksCompleted { get; set; }
    public string? LastError { get; set; }
    public RequestedMode PriorMode { get; set; }
    public bool AlreadyThawedAtStart { get; set; }

    public MaintenanceReport ToReport() => new()
    {
        Id = Id, Phase = Phase, StartedAt = StartedAt, DeadlineAt = DeadlineAt,
        TasksTotal = TasksTotal, TasksCompleted = TasksCompleted, LastError = LastError,
    };
}

/// <summary>
/// A simulation of the DMS Freeze engine behind <see cref="IFreezeEngineClient"/>: requested mode, current session (protected or thawed),
/// maintenance session with a deadline, restarts that only take effect when the test calls <see cref="Reboot"/>, and the engine's
/// <c>command_id</c> replay cache. Every call is recorded. Nothing here touches the machine.
/// </summary>
public class FakeEngine(FakeClock clock) : IFreezeEngineClient
{
    private readonly Dictionary<string, string> _replay = new(StringComparer.OrdinalIgnoreCase);
    private long _revision = 40;

    public FakeClock Clock { get; } = clock;

    public List<string> Calls { get; } = [];

    public List<object?> Requests { get; } = [];

    /// <summary>Operations that fail with the given exception (until removed). Failures are not remembered by the replay cache.</summary>
    public Dictionary<string, Exception> OpFailures { get; } = new(StringComparer.Ordinal);

    /// <summary>
    /// Operations that the engine carries out (and remembers by <c>command_id</c>) but whose answer never reaches the caller: the call fails
    /// with the given exception after the work was done, like a timeout or a lost connection.
    /// </summary>
    public Dictionary<string, Exception> CommitThenFail { get; } = new(StringComparer.Ordinal);

    // ----- simulated device state -----
    public bool Installed { get; set; } = true;
    public bool ProviderAvailable { get; set; } = true;
    public string Version { get; set; } = "0.1.0";
    public RequestedMode? RequestedMode { get; set; } = Dms.Freeze.Core.Models.RequestedMode.Frozen;
    public int? ThawRestartsRemaining { get; set; }

    /// <summary>The CURRENT session is thawed (the filter does not protect it).</summary>
    public bool SessionThawed { get; set; }

    public FakeSession? Session { get; set; }

    /// <summary>When set the report is the vhdx provider's and this Windows booted from that slot (<c>child_a</c>, <c>thaw</c>, <c>other</c>, ...).</summary>
    public string? BootedFrom { get; set; }
    public bool RestartPending { get; set; }

    /// <summary>When false the engine refuses to schedule restarts (the reboot-loop guard).</summary>
    public bool RestartSchedulable { get; set; } = true;

    public string RestartRefusalReason { get; set; } = "restart_loop_guard";
    public int Boots { get; private set; }
    public List<string> FilesCurrentExclusions { get; set; } = [];
    public List<string>? DurablePathsCurrent { get; set; }
    public RecoveryKeyReport? RecoveryKey { get; set; }
    public List<EngineEvent> Events { get; } = [];
    public List<string> AckedEventIds { get; } = [];
    public string? AckedKeyId { get; private set; }
    public List<string> OverlayLog { get; } = [];

    // ----- scripted overrides for the operations the handlers use -----
    public Func<SetModeRequest, SetModeResult>? SetModeOverride { get; set; }
    public Func<ConfigureRequest, ConfigureResult>? ConfigureOverride { get; set; }
    public Func<DiagnosticsRequest?, DiagnosticsResult>? DiagnosticsOverride { get; set; }
    public Func<HelloResult>? HelloOverride { get; set; }

    public int CountCalls(string op) => Calls.Count(c => c == op);

    public void Fail(string op, Exception exception) => OpFailures[op] = exception;

    public void Reboot()
    {
        Boots++;
        RestartPending = false;
        EnforceDeadlineIfPassed();
        SessionThawed = RequestedMode != Dms.Freeze.Core.Models.RequestedMode.Frozen;
        if (Session is { Phase: MaintenancePhase.ThawRequested } && SessionThawed)
        {
            Session.Phase = MaintenancePhase.ThawedVerified;
        }
    }

    /// <summary>The engine's own deadline: when it has passed the prior mode is re-requested for the next boot, even if nobody asks.</summary>
    public bool EnforceDeadlineIfPassed()
    {
        if (Session is { } session && Clock.Now >= session.DeadlineAt)
        {
            RequestedMode = session.PriorMode;
            Session = null;
            return true;
        }

        return false;
    }

    public ProtectionReport BuildReport(bool includeKey = true)
    {
        bool currentProtected = !SessionThawed;
        bool nextProtected = RequestedMode == Dms.Freeze.Core.Models.RequestedMode.Frozen;
        EffectiveState state = !ProviderAvailable
            ? EffectiveState.Unsupported
            : currentProtected ? EffectiveState.Protected : Session is not null ? EffectiveState.Maintenance : EffectiveState.Unprotected;

        var report = new ProtectionReport
        {
            CollectedAt = Clock.Now,
            Source = ReportSource.Engine,
            Engine = new EngineInfo { Installed = true, Reachable = true, Version = Version, ApiVersion = 1, InstallId = "install-1", OperatingMode = "managed" },
            ActiveProvider = ProviderAvailable ? "uwf" : null,
            Providers =
            [
                new ProviderReport { Id = "uwf", Available = ProviderAvailable, Reason = ProviderAvailable ? ProviderReason.Ok : ProviderReason.EditionUnsupported },
            ],
            RequestedMode = RequestedMode,
            EffectiveState = state,
            RestartRequired = RequestedMode is not null && currentProtected != nextProtected,
            ThawRestartsRemaining = ThawRestartsRemaining,
            Maintenance = Session?.ToReport(),
            // With no usable provider nothing is known about the volumes.
            Volumes = ProviderAvailable ? [new VolumeReport { Volume = "C:", ProtectedCurrent = currentProtected, ProtectedNext = nextProtected, Filesystem = "NTFS" }] : [],
            Exclusions = new ExclusionsReport { Files = [.. FilesCurrentExclusions], FilesCurrent = [.. FilesCurrentExclusions], DurablePathsCurrent = DurablePathsCurrent is null ? null : [.. DurablePathsCurrent] },
            Events = [.. Events.Where(e => !AckedEventIds.Contains(e.Id))],
            StateRevision = ++_revision,
        };
        if (BootedFrom is not null)
        {
            report.ActiveProvider = "vhdx";
            report.Boot = new BootReport { BootedFrom = BootedFrom };
        }

        if (includeKey && RecoveryKey is not null && AckedKeyId != RecoveryKey.KeyId)
        {
            report.RecoveryKey = new RecoveryKeyReport { KeyId = RecoveryKey.KeyId, SecretB64 = RecoveryKey.SecretB64 };
        }

        return report;
    }

    private T Mutate<T>(string op, string? commandId, object? request, Func<T> action)
        where T : MutationResult
    {
        Calls.Add(op);
        Requests.Add(request);
        if (OpFailures.TryGetValue(op, out Exception? failure))
        {
            throw failure;
        }

        if (commandId is not null && _replay.TryGetValue(commandId, out string? json))
        {
            T replay = FreezeJson.Deserialize<T>(json)!;
            replay.Replayed = true;
            return replay;
        }

        T result = action();
        if (commandId is not null)
        {
            _replay[commandId] = FreezeJson.Serialize(result);
        }

        if (CommitThenFail.TryGetValue(op, out Exception? lost))
        {
            throw lost;
        }

        return result;
    }

    private T Read<T>(string op, object? request, Func<T> action)
    {
        Calls.Add(op);
        Requests.Add(request);
        if (OpFailures.TryGetValue(op, out Exception? failure))
        {
            throw failure;
        }

        return action();
    }

    private RestartOutcome Restart(RestartRequest? request, bool onlyWhenNeeded = true)
    {
        RestartWhen when = request?.When ?? RestartWhen.None;
        var outcome = new RestartOutcome { Requested = when, DelaySeconds = request?.DelaySeconds };
        if (when == RestartWhen.None)
        {
            outcome.DeferredReason = "none_requested";
            return outcome;
        }

        if (!RestartSchedulable)
        {
            outcome.DeferredReason = RestartRefusalReason;
            return outcome;
        }

        RestartPending = true;
        outcome.Scheduled = true;
        outcome.Via = "shutdown";
        return outcome;
    }

    public Task<HelloResult> HelloAsync(CancellationToken cancellationToken = default) => Task.FromResult(Read("hello", null, () =>
    {
        if (!Installed)
        {
            throw new FreezeEngineUnavailableException("The DMS Freeze engine is not running.", serviceNotRunning: true);
        }

        return HelloOverride?.Invoke() ?? new HelloResult { Version = Version, InstallId = "install-1", OperatingMode = "managed", SupportedModes = ["frozen", "thawed", "thawed_restarts", "maintenance"] };
    }));

    public Task<ProtectionReport> GetStatusAsync(StatusRequest? request = null, CancellationToken cancellationToken = default) => Task.FromResult(Read("get_status", request, () =>
    {
        if (!Installed)
        {
            throw new FreezeEngineUnavailableException("The DMS Freeze engine is not running.", serviceNotRunning: true);
        }

        return BuildReport(request?.IncludeRecoveryKey ?? false);
    }));

    public Task<SetModeResult> SetModeAsync(SetModeRequest request, CancellationToken cancellationToken = default) => Task.FromResult(Mutate("set_mode", request.CommandId, request, () =>
    {
        if (SetModeOverride is not null)
        {
            return SetModeOverride(request);
        }

        if (request.Mode is Dms.Freeze.Core.Models.RequestedMode.ThawedLocked or Dms.Freeze.Core.Models.RequestedMode.AuditOnly)
        {
            throw new FreezeApiException(ErrorCodes.InvalidRequest, $"{request.Mode.ToWire()} is not supported in this build.");
        }

        if (Session is not null)
        {
            throw new FreezeApiException(ErrorCodes.MaintenanceActive, "A maintenance session is active; end it before changing the mode.");
        }

        RequestedMode = request.Mode;
        ThawRestartsRemaining = request.Mode == Dms.Freeze.Core.Models.RequestedMode.ThawedRestarts ? request.Restarts : null;
        bool nextProtected = request.Mode == Dms.Freeze.Core.Models.RequestedMode.Frozen;
        return new SetModeResult
        {
            Accepted = true,
            RequestedMode = request.Mode,
            ThawRestartsRemaining = ThawRestartsRemaining,
            StateRevision = ++_revision,
            NextSessionVerified = true,
            RestartRequired = nextProtected == SessionThawed,
            Restart = Restart(request.Restart),
        };
    }));

    public Task<ConfigureResult> ConfigureAsync(ConfigureRequest request, CancellationToken cancellationToken = default) => Task.FromResult(Mutate("configure", request.CommandId, request, () =>
    {
        if (ConfigureOverride is not null)
        {
            return ConfigureOverride(request);
        }

        return new ConfigureResult
        {
            Provider = "uwf",
            Applied = ["engine directories excluded", "volume C: protected for the next session"],
            RequestedMode = RequestedMode,
            StateRevision = ++_revision,
            NextSessionVerified = true,
            Restart = Restart(request.Restart),
        };
    }));

    public Task<BeginMaintenanceResult> BeginMaintenanceAsync(BeginMaintenanceRequest request, CancellationToken cancellationToken = default) => Task.FromResult(Mutate("begin_maintenance", request.CommandId, request, () =>
    {
        if (request.LockUsers)
        {
            throw new FreezeApiException(ErrorCodes.InvalidRequest, "lock_users is not supported in this build.");
        }

        if (Session is not null)
        {
            throw new FreezeApiException(ErrorCodes.MaintenanceActive, "A maintenance session is already active.");
        }

        if (RequestedMode is null or Dms.Freeze.Core.Models.RequestedMode.EmergencyRecovery)
        {
            throw new FreezeApiException(ErrorCodes.StateConflict, "The engine cannot start maintenance in its current mode.");
        }

        bool alreadyThawed = SessionThawed;
        Session = new FakeSession
        {
            Id = request.MaintenanceId ?? Guid.NewGuid().ToString(),
            Phase = alreadyThawed ? MaintenancePhase.ThawedVerified : MaintenancePhase.ThawRequested,
            StartedAt = Clock.Now,
            DeadlineAt = Clock.Now.AddMinutes(request.DurationMinutes),
            TasksTotal = request.TasksTotal,
            PriorMode = RequestedMode.Value,
            AlreadyThawedAtStart = alreadyThawed,
        };
        RequestedMode = Dms.Freeze.Core.Models.RequestedMode.Maintenance;
        RestartOutcome restart = alreadyThawed
            ? new RestartOutcome { Requested = request.Restart?.When ?? RestartWhen.None, DeferredReason = "already_thawed" }
            : Restart(request.Restart);
        return new BeginMaintenanceResult
        {
            Maintenance = Session.ToReport(),
            AlreadyThawed = alreadyThawed,
            NextSessionVerified = true,
            RestartRequired = !alreadyThawed,
            StateRevision = ++_revision,
            Restart = restart,
        };
    }));

    public Task<UpdateMaintenanceResult> UpdateMaintenanceAsync(UpdateMaintenanceRequest request, CancellationToken cancellationToken = default) => Task.FromResult(Mutate("update_maintenance", request.CommandId, request, () =>
    {
        if (Session is null || (request.MaintenanceId is not null && !string.Equals(request.MaintenanceId, Session.Id, StringComparison.OrdinalIgnoreCase)))
        {
            throw new FreezeApiException(ErrorCodes.MaintenanceNotFound, "No maintenance session is active.");
        }

        if (request.Phase is { } phase)
        {
            if (!StateMachine.IsAllowedPhaseChange(Session.Phase, phase))
            {
                throw new FreezeApiException(ErrorCodes.StateConflict, $"A maintenance session cannot move from {Session.Phase} to {phase}.");
            }

            Session.Phase = phase;
        }

        Session.TasksTotal = request.TasksTotal ?? Session.TasksTotal;
        Session.TasksCompleted = request.TasksCompleted ?? Session.TasksCompleted;
        Session.LastError = request.LastError is null ? Session.LastError : request.LastError.Length == 0 ? null : request.LastError;
        return new UpdateMaintenanceResult { Maintenance = Session.ToReport(), StateRevision = ++_revision };
    }));

    public Task<EndMaintenanceResult> EndMaintenanceAsync(EndMaintenanceRequest request, CancellationToken cancellationToken = default) => Task.FromResult(Mutate("end_maintenance", request.CommandId, request, () =>
    {
        if (Session is null || (request.MaintenanceId is not null && !string.Equals(request.MaintenanceId, Session.Id, StringComparison.OrdinalIgnoreCase)))
        {
            throw new FreezeApiException(ErrorCodes.MaintenanceNotFound, "No maintenance session is active.");
        }

        RequestedMode prior = Session.PriorMode;
        MaintenancePhase final = request.Outcome switch
        {
            "failed" => MaintenancePhase.Failed,
            "cancelled" => MaintenancePhase.Cancelled,
            _ => MaintenancePhase.Completed,
        };
        string id = Session.Id;
        Session = null;
        RequestedMode = prior;
        return new EndMaintenanceResult
        {
            MaintenanceId = id,
            FinalPhase = final,
            RequestedMode = prior,
            NextSessionVerified = true,
            RestartRequired = (prior == Dms.Freeze.Core.Models.RequestedMode.Frozen) == SessionThawed,
            StateRevision = ++_revision,
            Restart = Restart(request.Restart),
        };
    }));

    public Task<DiscardMaintenanceResult> DiscardMaintenanceAsync(DiscardMaintenanceRequest request, CancellationToken cancellationToken = default) => Task.FromResult(Mutate("discard_maintenance", request.CommandId, request, () =>
    {
        if (Session is null && RequestedMode is not (Dms.Freeze.Core.Models.RequestedMode.Thawed or Dms.Freeze.Core.Models.RequestedMode.Maintenance))
        {
            throw new FreezeApiException(ErrorCodes.StateConflict, "There is nothing to discard.");
        }

        string? id = Session?.Id;
        Session = null;
        RequestedMode = Dms.Freeze.Core.Models.RequestedMode.Frozen;
        return new DiscardMaintenanceResult
        {
            MaintenanceId = id,
            RequestedMode = Dms.Freeze.Core.Models.RequestedMode.Frozen,
            NextSessionVerified = true,
            RestartRequired = true,
            StateRevision = ++_revision,
            Restart = Restart(request.Restart),
        };
    }));

    public Task<GetEventsResult> GetEventsAsync(GetEventsRequest? request = null, CancellationToken cancellationToken = default) =>
        Task.FromResult(Read("get_events", request, () => new GetEventsResult()));

    public Task<AckEventsResult> AckEventsAsync(IEnumerable<string> eventIds, CancellationToken cancellationToken = default) => Task.FromResult(Read("ack_events", eventIds.ToArray(), () =>
    {
        string[] ids = eventIds.ToArray();
        AckedEventIds.AddRange(ids);
        return new AckEventsResult { Acked = ids.Length };
    }));

    public Task<AckRecoveryKeyResult> AckRecoveryKeyAsync(string keyId, CancellationToken cancellationToken = default) => Task.FromResult(Read("ack_recovery_key", keyId, () =>
    {
        AckedKeyId = keyId;
        return new AckRecoveryKeyResult { Acknowledged = true };
    }));

    public Task<RecoveryChallengeResult> RecoveryChallengeAsync(string purpose, CancellationToken cancellationToken = default) =>
        throw new NotSupportedException("The agent never issues recovery challenges.");

    public Task<RecoveryRedeemResult> RecoveryRedeemAsync(RecoveryRedeemRequest request, CancellationToken cancellationToken = default) =>
        throw new NotSupportedException("The agent never redeems recovery codes.");

    public Task<SetLocalPasswordResult> SetLocalPasswordAsync(string passwordHash, string? commandId = null, CancellationToken cancellationToken = default) =>
        Task.FromResult(Mutate("set_local_password", commandId, passwordHash, () => new SetLocalPasswordResult { Configured = true }));

    public Task<DiagnosticsResult> DiagnosticsAsync(DiagnosticsRequest? request = null, CancellationToken cancellationToken = default) => Task.FromResult(Read("diagnostics", request, () =>
    {
        if (DiagnosticsOverride is not null)
        {
            return DiagnosticsOverride(request);
        }

        return new DiagnosticsResult
        {
            Preflight = [PreflightCheck.Pass("windows", "Windows 11 Enterprise"), PreflightCheck.Warn("fast_startup", "Fast startup is on")],
            Events = [.. Events],
            EngineLogTail = ["2026-11-27 10:00:00 engine started"],
            Report = BuildReport(includeKey: false),
        };
    }));

    public Task<ScheduleRestartResult> ScheduleRestartAsync(ScheduleRestartRequest request, CancellationToken cancellationToken = default) => Task.FromResult(Mutate("schedule_restart", request.CommandId, request, () =>
        new ScheduleRestartResult { Restart = Restart(new RestartRequest { When = request.When, DelaySeconds = request.DelaySeconds, Message = request.Message }) }));

    public Task<CancelRestartResult> CancelRestartAsync(CancellationToken cancellationToken = default) => Task.FromResult(Read("cancel_restart", null, () =>
    {
        bool had = RestartPending;
        RestartPending = false;
        return new CancelRestartResult { Cancelled = had };
    }));

    public Task<CommitResult> CommitFileAsync(string path, CancellationToken cancellationToken = default) =>
        Task.FromResult(Mutate("commit_file", null, path, () => new CommitResult { Target = path }));

    public Task<CommitResult> CommitRegistryAsync(string key, string? value = null, CancellationToken cancellationToken = default) =>
        Task.FromResult(Mutate("commit_registry", null, key, () => new CommitResult { Target = key }));
}
