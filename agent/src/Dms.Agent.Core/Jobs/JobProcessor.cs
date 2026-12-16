using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protection.Maintenance;
using Dms.Agent.Core.Protection.Native;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using System.Diagnostics;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;

namespace Dms.Agent.Core.Jobs;

public interface IJobHandler
{
    string JobType { get; }
    Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken);
}

/// <summary>A handler that needs the whole signed command, not only its envelope (the maintenance orchestrator persists it and verifies it again later).</summary>
public interface ISignedCommandJobHandler : IJobHandler
{
    Task<(string Status, int ExitCode, object? Result)> ExecuteSignedAsync(SignedCommandDto command, CancellationToken cancellationToken);
}

/// <summary>Status values with a meaning to the job processor besides the ones that are posted as they are.</summary>
public static class JobStatuses
{
    /// <summary>The handler continues in the background and posts its single result itself, later. Nothing is posted now.</summary>
    public const string Deferred = "deferred";
}

/// <summary>What the job processor needs from the server connection (<see cref="ApiClient"/>); tests substitute a fake.</summary>
public interface IDeviceJobApi
{
    /// <summary>The id of this device, or <c>null</c> when it is not enrolled. Commands signed for another device are refused.</summary>
    string? CurrentDeviceId { get; }

    Task<List<KeysetKeyDto>> GetKeysetAsync(CancellationToken cancellationToken);

    Task AckAsync(string jobRunId, CancellationToken cancellationToken);

    Task ResultAsync(
        string jobRunId,
        string status,
        int? exitCode,
        object? resultPayload,
        Dictionary<string, object?>? resultMeta,
        CancellationToken cancellationToken);
}

/// <summary>Wiring of a <see cref="JobProcessor"/> beyond the server connection. Production uses the defaults; tests inject fakes.</summary>
internal sealed class JobProcessorOptions
{
    public required ProtectionRuntime Runtime { get; init; }

    /// <summary>Handlers that replace (same job type) or extend the built-in ones.</summary>
    public IEnumerable<IJobHandler>? Handlers { get; init; }

    /// <summary>Whether <c>DMS_SIGNATURE_BYPASS</c> is on. Defaults to the verifier's own reading of the variable.</summary>
    public Func<bool>? SignatureBypassActive { get; init; }

    public MaintenanceOptions? Maintenance { get; init; }

    /// <summary>Where the replay state is persisted (<c>null</c>: memory only, as in tests).</summary>
    public string? ReplayStatePath { get; init; }

    /// <summary>The signed agent policy (run_command, download origins, ...). Defaults to the production store.</summary>
    public Dms.Agent.Core.Security.AgentPolicyStore? Policy { get; init; }

    /// <summary>Where run_command is audited (<c>null</c>: the default folder).</summary>
    public string? RunCommandAuditPath { get; init; }

    public NativeInstallOptions? NativeInstall { get; init; }

    /// <summary>The DMS Identity Agent lifecycle (default: the real one). Tests pass one built on fakes.</summary>
    public Dms.Agent.Core.Identity.Logon.LogonRuntime? IdentityLogon { get; init; }

    /// <summary>The time limit of a job by its type (default: <see cref="JobProcessor.DefaultJobTimeout"/>). Tests shorten it.</summary>
    public Func<string, TimeSpan>? JobTimeout { get; init; }

    /// <summary>The durable outbox for job results that could not be delivered (<c>null</c>: a result is posted directly, as in tests).</summary>
    public ResultOutbox? Outbox { get; init; }

    /// <summary>Where applied policies are kept for drift checks (<c>null</c>: not kept, as in tests).</summary>
    public Dms.Agent.Core.Policies.PolicyEnforcementStore? PolicyStore { get; init; }

    /// <summary>How old the protection state used for <c>protection_notice</c> may be before it is refreshed.</summary>
    public TimeSpan NoticeMaxAge { get; init; } = TimeSpan.FromSeconds(30);
}

public sealed class JobProcessor
{
    private readonly IDeviceJobApi _api;
    private readonly CommandEnvelopeVerifier _verifier;
    private readonly CommandEnvelopeVerifier _resumeVerifier;
    private readonly ReplayProtector _replay;
    private readonly HashSet<string> _inFlight = new(StringComparer.Ordinal);
    private readonly Dictionary<string, IJobHandler> _handlers;
    private readonly ProtectionRuntime _runtime;
    private readonly MaintenanceOrchestrator _maintenance;
    private readonly NativeInstallRunner _nativeInstall;
    private readonly Dms.Agent.Core.Imaging.ImagingRunner? _imaging;
    private readonly Dms.Agent.Core.Imaging.ImagingReporter? _imagingReporter;
    private readonly Dms.Agent.Core.Imaging.AgentSealHandler? _sealHandler;
    private CancellationToken _lifetime = CancellationToken.None;
    private readonly Dms.Agent.Core.Identity.IdentityRuntime _identity;
    private readonly Dms.Agent.Core.Identity.Logon.LogonRuntime _logon;
    private readonly Dms.Agent.Core.Classroom.ClassroomRuntime _classroom;
    private readonly Dms.Agent.Core.Printing.PrintRuntime _printing;
    private readonly Dms.Agent.Core.Power.PowerRuntime _power;
    private readonly SemaphoreSlim _softwareGate = new(1, 1);

    /// <summary>Set when an <c>update_agent</c> job staged the updater during the current <see cref="ProcessAsync"/> batch: the updater stops this service shortly after.</summary>
    private volatile bool _agentUpdateStaged;
    private readonly Func<bool> _signatureBypassActive;
    private readonly TimeSpan _noticeMaxAge;
    private readonly Func<string, TimeSpan> _jobTimeout;
    private readonly ResultOutbox? _outbox;
    private static readonly bool SignatureDebugEnabled =
        string.Equals(Environment.GetEnvironmentVariable("DMS_SIGNATURE_DEBUG"), "true", StringComparison.OrdinalIgnoreCase);

    public JobProcessor(ApiClient apiClient)
        : this(apiClient, ProtectionRuntime.Default)
    {
    }

    public JobProcessor(ApiClient apiClient, ProtectionRuntime runtime)
        : this((IDeviceJobApi)apiClient, new JobProcessorOptions
        {
            Runtime = runtime,
            ReplayStatePath = Path.Combine(apiClient.SecurityContext.SecurityDirectory, "replay-state.json"),
            Policy = apiClient.SecurityContext.Policy,
            RunCommandAuditPath = Path.Combine(apiClient.SecurityContext.SecurityDirectory, "audit", "run-command.jsonl"),
            Outbox = new ResultOutbox(ResultOutbox.DirectoryUnder(apiClient.SecurityContext.SecurityDirectory), apiClient.SecurityContext.Secrets),
            PolicyStore = new Dms.Agent.Core.Policies.PolicyEnforcementStore(Dms.Agent.Core.Policies.PolicyEnforcementStore.DirectoryUnder(apiClient.SecurityContext.SecurityDirectory)),
        })
    {
    }

    internal JobProcessor(IDeviceJobApi api, JobProcessorOptions options)
    {
        _api = api;
        _runtime = options.Runtime;
        // The replay state of the live verifier survives a restart of the service (a captured, unexpired command cannot be replayed by restarting the agent).
        _replay = new ReplayProtector(options.ReplayStatePath);
        _verifier = new CommandEnvelopeVerifier(_replay);
        _resumeVerifier = new CommandEnvelopeVerifier(new ReplayProtector());
        _signatureBypassActive = options.SignatureBypassActive ?? (() => CommandEnvelopeVerifier.SignatureBypassActive);
        _noticeMaxAge = options.NoticeMaxAge;
        _jobTimeout = options.JobTimeout ?? DefaultJobTimeout;
        _outbox = options.Outbox;

        _maintenance = new MaintenanceOrchestrator(
            _runtime,
            new MaintenanceStateStore(_runtime.Paths.MaintenanceStateDirectory, _runtime.HardenDirectory, _runtime.StateLink.Allows),
            new MaintenanceTaskExecutor(this),
            new MaintenanceResultSink(this),
            VerifyPersistedCommandAsync,
            options.Maintenance);

        _nativeInstall = new NativeInstallRunner(
            _runtime,
            new NativeInstallStore(_runtime.Paths.NativeInstallStateDirectory, _runtime.HardenDirectory),
            new NativeInstallResultSink(this),
            VerifyPersistedCommandAsync,
            options.NativeInstall);
        _runtime.Reports.NativeInstallReport = _nativeInstall.CurrentReport;
        _runtime.Reports.NativeInstallEvents = _nativeInstall.PendingEvents;
        _runtime.Reports.NativeInstallEventsAcknowledged = _nativeInstall.AcknowledgeEvents;
        _runtime.Reports.IsAgentEventId = _nativeInstall.IsAgentEventId;

        // Imaging (golden images): deferred jobs and the post-re-image report; only with a server connection that offers the imaging API.
        if (api is Dms.Agent.Core.Imaging.IImagingApi imagingApi)
        {
            _imaging = new Dms.Agent.Core.Imaging.ImagingRunner(_runtime, imagingApi, new ImagingResultSink(this));
            _imagingReporter = new Dms.Agent.Core.Imaging.ImagingReporter(imagingApi, _imaging.RecoveryRoot, _runtime.Log);
            _sealHandler = new Dms.Agent.Core.Imaging.AgentSealHandler(imagingApi, () => Dms.Agent.Core.Runtime.AgentSeal.ForMachine(Dms.Agent.Core.Runtime.AgentBootstrapConfiguration.Load()));
        }

        var handlers = new List<IJobHandler>
        {
            new Handlers.WingetInstallHandler(),
            new Handlers.WingetUninstallHandler(),
            new Handlers.MsiInstallHandler(),
            new Handlers.MsiUninstallHandler(),
            new Handlers.ExeInstallHandler(),
            new Handlers.CustomInstallHandler(),
            new Handlers.ArchiveInstallHandler(),
            new Handlers.ExeUninstallHandler(),
            new Handlers.ArchiveUninstallHandler(),
            new Handlers.SoftwareInventoryReconcileHandler(),
            new Handlers.PolicyApplyHandler(new EngineWorkstationProtectionRule(_runtime), _signatureBypassActive, null, null) { EnforcementStore = options.PolicyStore, StoredPolicies = options.PolicyStore is { } kept ? kept.VerifiedEntries : null },
            new Dms.Agent.Core.Lockdown.AppControlRevertToAuditHandler(Dms.Agent.Core.Lockdown.AppControlRuleHolder.Instance),
            new Dms.Agent.Core.Lockdown.AppControlRemoveHandler(Dms.Agent.Core.Lockdown.AppControlRuleHolder.Instance),
            new Dms.Agent.Core.Lockdown.AppControlReportHandler(Dms.Agent.Core.Lockdown.AppControlRuleHolder.Instance),
            new Handlers.ScriptHandler(options.Policy ?? Dms.Agent.Core.Security.AgentPolicyStore.Default, options.RunCommandAuditPath),
            new Handlers.AgentPolicyHandler(options.Policy ?? Dms.Agent.Core.Security.AgentPolicyStore.Default),
            new Handlers.SnapshotCreateHandler(),
            new Handlers.SnapshotRestoreHandler(),
            new Handlers.AgentUpdateHandler(),
            new Handlers.AgentUninstallHandler(_runtime.Reports),
            new Handlers.DomainLeaveHandler(_runtime.Reports),
            new Dms.Agent.Core.CodeSigning.CodeSigningTrustHandler(),

            // DMS Freeze (contract section 4).
            new ProtectionSetModeHandler(_runtime),
            new ProtectionConfigureHandler(_runtime),
            new ProtectionStatusHandler(_runtime),
            new ProtectionDiagnosticsHandler(_runtime),
            new ProtectionMaintenanceHandler(_maintenance),
            new ProtectionMaintenanceCancelHandler(_runtime, _maintenance),
            new ProtectionDiscardMaintenanceHandler(_runtime, _maintenance),
            new ProtectionEngineInstallHandler(_runtime),
            new ProtectionEngineUninstallHandler(_runtime),
            new ProtectionNativePreflightHandler(_runtime),
            new ProtectionNativeInstallHandler(_nativeInstall),
            new ProtectionNativeUninstallHandler(_runtime),
            new ProtectionNativeBootOnceHandler(_runtime),
            new ProtectionSetLocalPasswordHandler(_runtime),
            new PowerActionHandler(_runtime),
            new NotifyUsersHandler(_runtime),
            new WakeOnLanHandler(_runtime),
        };

        // Local administrator password rotation and temporary admin rights (agent/src/Dms.Agent.Core/Identity).
        _identity = new Dms.Agent.Core.Identity.IdentityRuntime(new Dms.Agent.Core.Identity.IdentityStore(Path.Combine(_runtime.Paths.AgentStateDirectory, "identity"), _runtime.HardenDirectory), protection: _runtime.Reports);
        handlers.AddRange(_identity.Handlers);
        // DMS Identity Agent lifecycle (credential provider + logon service): agent/src/Dms.Agent.Core/Identity/Logon.
        _logon = options.IdentityLogon ?? Dms.Agent.Core.Identity.Logon.LogonRuntime.CreateDefault(_runtime.Reports, (kind, detail) => Dms.Agent.Core.Security.AgentSecurityContext.Current.Events.Record(kind, detail));
        handlers.AddRange(_logon.Handlers);
        // Classroom & lab management (lab profiles, screen lock, usage report): agent/src/Dms.Agent.Core/Classroom.
        _classroom = Dms.Agent.Core.Classroom.ClassroomRuntime.CreateDefault(_runtime.Paths.AgentStateDirectory, _runtime.HardenDirectory);
        handlers.AddRange(_classroom.Handlers);
        // Printing (print_sync): printers and PaperCut client settings, re-applied at service start: agent/src/Dms.Agent.Core/Printing.
        _printing = Dms.Agent.Core.Printing.PrintRuntime.CreateDefault(_runtime.Paths.AgentStateDirectory, _runtime.HardenDirectory);
        // Wake-on-LAN readiness (power_prepare) and its re-apply at start: agent/src/Dms.Agent.Core/Power.
        _power = Dms.Agent.Core.Power.PowerRuntime.CreateDefault(_runtime);

        _handlers = new Dictionary<string, IJobHandler>(StringComparer.OrdinalIgnoreCase);
        // Patch management (patch_scan / patch_install / patch_policy): WUA COM + WUfB policy registry values, protection aware.
        foreach (IJobHandler handler in handlers.Concat(Dms.Agent.Core.Patch.PatchHandlers.Create(_runtime.Reports)).Concat(Dms.Agent.Core.Remote.RemoteHandlers.Create()).Concat(Dms.Agent.Core.Network.NetworkHandlers.Create()).Concat(Dms.Agent.Core.GroupPolicy.GroupPolicyHandlers.Create(new Dms.Agent.Core.Protection.Platform.WtsApi())).Concat(Dms.Agent.Core.Printing.PrintingHandlers.Create(_printing)).Concat(Dms.Agent.Core.Diagnostics.DiagnosticsHandlers.Create(() => (_api as ApiClient)?.ConfiguredServerUrl, _outbox, _signatureBypassActive, CollectProtectionForDiagnosticsAsync, _printing.Ledger)).Concat([_power.Handler]).Concat(Dms.Agent.Core.Backup.BackupHandlers.Create(_runtime.Paths.AgentStateDirectory, _runtime.HardenDirectory)).Concat(_imaging is null ? [] : Dms.Agent.Core.Imaging.ImagingHandlers.Create(_imaging, () => _lifetime)).Concat(_sealHandler is null ? [] : [_sealHandler]).Concat(options.Handlers ?? []))
        {
            _handlers[handler.JobType] = handler;
        }
    }

    /// <summary>The handlers by job type (tests look at what is registered).</summary>
    internal IReadOnlyDictionary<string, IJobHandler> Handlers => _handlers;

    /// <summary>The maintenance orchestrator (tests drive it directly).</summary>
    internal MaintenanceOrchestrator Maintenance => _maintenance;

    /// <summary>
    /// Continues a maintenance run that was interrupted by a restart of the agent or of the device. It runs in the background and never
    /// blocks the caller; the worker calls it when it starts and before every check-in, so the run goes on even while the server is not reachable.
    /// </summary>
    public void ResumePendingMaintenance(CancellationToken lifetime)
    {
        _lifetime = lifetime;
        _maintenance.ResumeIfPending(lifetime);
        _nativeInstall.ResumeIfPending(lifetime);
        _imaging?.ResumeIfPending(lifetime); // an imaging download continues where it stopped
        _imagingReporter?.RunInBackground(lifetime); // after a re-image: the WinPE result, and a capture upload
        _logon.Start(); // crash-loop watch of the sign-in credential provider (only does anything when it is installed)
        _identity.Start(); // enforces the expiry of temporary admin rights, also after a restart
        _classroom.Start(); // resumes (or reverts, once expired) the lab profile of a running class
        _printing.Start(lifetime); // re-applies the stored signed printer state (once per process, in the background)
        _power.Start(); // re-applies the Wake-on-LAN settings of a prepared PC (a frozen PC loses them at each restart), once per process
    }

    /// <summary>The native install runner (tests drive it directly).</summary>
    internal NativeInstallRunner NativeInstall => _nativeInstall;

    public async Task ProcessAsync(List<SignedCommandDto> commands, CancellationToken cancellationToken, DateTimeOffset? verificationNowUtc = null)
    {
        ResumePendingMaintenance(cancellationToken);

        _verifier.UpdateKeys(await _api.GetKeysetAsync(cancellationToken));

        _agentUpdateStaged = false;
        foreach (var command in commands)
        {
            if (_agentUpdateStaged)
            {
                // The agent update is staged and the updater is about to stop this service. A command started now would be cut off in the
                // middle (found on a laptop: an engine install next to the update failed with "The operation was canceled."). It is neither
                // verified nor acknowledged, so it stays pending server-side and is delivered again after the new agent checks in.
                _runtime.Log.Info($"Command {command.Envelope.CommandId} was not started because the agent is updating itself; it is delivered again after the update.");
                continue;
            }

            bool accepted = false;
            bool ackFailed = false;
            try
            {
                _verifier.Verify(command, verificationNowUtc, _api.CurrentDeviceId);
                accepted = true;
                lock (_inFlight)
                {
                    _inFlight.Add(command.Envelope.CommandId);
                }

                try
                {
                    await _api.AckAsync(command.Envelope.CommandId, cancellationToken);
                }
                catch
                {
                    ackFailed = true;
                    throw;
                }

                await ExecuteVerifiedAsync(command, cancellationToken);
            }
            catch (Exception ex) when (ackFailed && _outbox is not null)
            {
                // The server could not even be reached to acknowledge the command: the job never started, so this is not a job failure
                // and nothing is queued for it (a "failed" result would be replayed later as if the job had run). It stays pending
                // server-side and is delivered again after a later check-in.
                _runtime.Log.Warning($"Command {command.Envelope.CommandId} could not be acknowledged ({ex.GetType().Name}); it was not run.");
            }
            catch (Exception ex)
            {
                try
                {
                    await ReportFailureAsync(command, ex, verificationNowUtc, cancellationToken);
                }
                catch (Exception reportEx) when (!(reportEx is OperationCanceledException && cancellationToken.IsCancellationRequested))
                {
                    // The failure of one command (even the failure to report it) must not stop the commands queued behind it.
                    _runtime.Log.Warning($"The failure of command {command.Envelope.CommandId} could not be reported ({reportEx.GetType().Name}); the remaining commands continue.");
                }
            }
            finally
            {
                if (accepted)
                {
                    lock (_inFlight)
                    {
                        _inFlight.Remove(command.Envelope.CommandId);
                    }
                }
            }
        }
    }

    /// <summary>Posts a result and remembers its outcome, so a re-delivery of the command can be answered truthfully (see <see cref="AnswerRedeliveryAsync"/>).</summary>
    private async Task PostResultAsync(
        string jobRunId, string status, int? exitCode, object? resultPayload, Dictionary<string, object?>? resultMeta, CancellationToken cancellationToken)
    {
        // Recorded before the post: when the server cannot be reached, the job still ran, and its re-delivery must say so (not "interrupted").
        _replay.Mark(jobRunId, new CommandOutcome(CommandOutcome.Completed, status, exitCode));
        if (_outbox is null)
        {
            await _api.ResultAsync(jobRunId, status, exitCode, resultPayload, resultMeta, cancellationToken);
            return;
        }

        // Durable first: the result is on disk (DPAPI-protected) before the first send, so an offline device or a server error no longer
        // loses it. The queue is then flushed in order; what cannot be delivered now is retried with backoff on later check-ins, and the
        // server de-duplicates by idempotency key, so a crash between send and delete is harmless.
        try
        {
            _outbox.Enqueue(jobRunId, status, exitCode, resultPayload, resultMeta);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or System.Security.Cryptography.CryptographicException or JsonException)
        {
            _runtime.Log.Warning($"The result outbox is unavailable ({ex.GetType().Name}); posting the result of {jobRunId} directly.");
            await _api.ResultAsync(jobRunId, status, exitCode, resultPayload, resultMeta, cancellationToken);
            return;
        }

        await FlushOutboxAsync(cancellationToken);
    }

    /// <summary>Replays the queued results oldest-first; returns how many were delivered. A delivery failure never throws: it backs the entry off.</summary>
    public Task<int> FlushOutboxAsync(CancellationToken cancellationToken)
    {
        if (_outbox is null)
        {
            return Task.FromResult(0);
        }

        return _outbox.ReplayAsync(
            (entry, token) => _api.ResultAsync(entry.JobRunId, entry.Status, entry.ExitCode, entry.SendablePayload(), entry.SendableMeta(), token),
            cancellationToken);
    }

    /// <summary>
    /// A command the agent accepted before is delivered again (the server did not see the result). It is never run twice, but the answer is
    /// truthful instead of a bare E_REPLAY: the stored result is posted again; a command whose handler posts later is left alone; a command that
    /// was accepted but has no result (the agent restarted or lost contact mid-job) is failed with E_INTERRUPTED. Returns false when the id is unknown.
    /// </summary>
    private async Task<bool> AnswerRedeliveryAsync(SignedCommandDto command, CancellationToken cancellationToken)
    {
        string id = command.Envelope.CommandId;
        CommandOutcome? outcome = _replay.Lookup(id);
        if (outcome is null)
        {
            return false;
        }

        bool inFlight;
        lock (_inFlight)
        {
            inFlight = _inFlight.Contains(id);
        }

        if (inFlight || outcome.State == CommandOutcome.Deferred)
        {
            return true; // still running here, or a background handler posts the result: nothing to add.
        }

        if (outcome.State == CommandOutcome.Completed)
        {
            var again = new Dictionary<string, object?>
            {
                ["redelivered"] = true,
                ["message"] = "This command had already been run; only its outcome is sent again. It was not run a second time.",
            };
            await PostResultAsync(id, outcome.Status ?? "failed", outcome.ExitCode ?? 1, again, BuildResultMeta(command.Envelope, outcome.Status ?? "failed", outcome.ExitCode ?? 1, again, 0L), cancellationToken);
            return true;
        }

        var interrupted = new Dictionary<string, object?>
        {
            ["error"] = ErrorCodes.Interrupted,
            ["message"] = "The agent restarted or lost contact while this command was being accepted or run; it was not re-run.",
        };
        await PostResultAsync(id, "failed", 1, interrupted, BuildResultMeta(command.Envelope, "failed", 1, interrupted, 0L), cancellationToken);
        return true;
    }

    private async Task ReportFailureAsync(SignedCommandDto command, Exception ex, DateTimeOffset? verificationNowUtc, CancellationToken cancellationToken)
    {
        if (string.Equals(ex.Message, ErrorCodes.Replay, StringComparison.Ordinal) && await AnswerRedeliveryAsync(command, cancellationToken))
        {
            return;
        }

        if (string.Equals(ex.Message, ErrorCodes.WrongDevice, StringComparison.Ordinal))
        {
            // Signed for another device (a replayed or misrouted command): nothing is acknowledged or executed. The refusal is logged
            // here and reported for the run id; the server only accepts that report when the run really is this device's.
            string type = command.Envelope.Type.Length <= 64 ? command.Envelope.Type : command.Envelope.Type[..64];
            _runtime.Log.Warning($"Refused a command that was signed for another device (type {type}, run {command.Envelope.CommandId}).");
            await TryReportRefusalAsync(command, ex.Message, cancellationToken);
            return;
        }

        if (string.Equals(ex.Message, ErrorCodes.Expired, StringComparison.Ordinal))
        {
            var result = new
            {
                error = ex.Message,
                now_utc = DateTimeOffset.UtcNow.ToString("O"),
                verification_now_utc = (verificationNowUtc?.ToUniversalTime() ?? DateTimeOffset.UtcNow).ToString("O"),
                issued_at_utc = command.Envelope.IssuedAt.ToUniversalTime().ToString("O"),
                expires_at_utc = command.Envelope.ExpiresAt.ToUniversalTime().ToString("O"),
            };
            await PostResultAsync(command.Envelope.CommandId, "failed", 1, result, BuildResultMeta(command.Envelope, "failed", 1, result, 0L), cancellationToken);
            return;
        }

        if (SignatureDebugEnabled && string.Equals(ex.Message, ErrorCodes.PayloadHash, StringComparison.Ordinal))
        {
            var diagnostics = _verifier.BuildPayloadHashDiagnostics(command);
            var result = new
            {
                error = ex.Message,
                payload_hash_debug = diagnostics,
            };
            await PostResultAsync(command.Envelope.CommandId, "failed", 1, result, BuildResultMeta(command.Envelope, "failed", 1, result, 0L), cancellationToken);
            return;
        }

        if (SignatureDebugEnabled && string.Equals(ex.Message, ErrorCodes.SigInvalid, StringComparison.Ordinal))
        {
            var diagnostics = _verifier.BuildSignatureDiagnostics(command);
            var result = new
            {
                error = ex.Message,
                signature_debug = diagnostics,
            };
            await PostResultAsync(command.Envelope.CommandId, "failed", 1, result, BuildResultMeta(command.Envelope, "failed", 1, result, 0L), cancellationToken);
            return;
        }

        var failure = new { error = ex.Message };
        await PostResultAsync(command.Envelope.CommandId, "failed", 1, failure, BuildResultMeta(command.Envelope, "failed", 1, failure, 0L), cancellationToken);
    }

    private async Task TryReportRefusalAsync(SignedCommandDto command, string code, CancellationToken cancellationToken)
    {
        try
        {
            var failure = new { error = code };
            await PostResultAsync(command.Envelope.CommandId, "failed", 1, failure, BuildResultMeta(command.Envelope, "failed", 1, failure, 0L), cancellationToken);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            // The run belongs to another device, so the server will not take the report: that is the expected outcome here.
            _runtime.Log.Info($"The refusal of a command for another device was not accepted by the server ({ex.GetType().Name}).");
        }
    }

    /// <summary>Runs a command whose signature, expiry and replay check passed and which was acknowledged, and posts its result.</summary>
    internal async Task ExecuteVerifiedAsync(SignedCommandDto command, CancellationToken cancellationToken)
    {
        CommandEnvelopeDto envelope = command.Envelope;
        if (!_handlers.TryGetValue(envelope.Type, out var handler))
        {
            await PostResultAsync(envelope.CommandId, "failed", 1, new { error = ErrorCodes.Unsupported }, BuildResultMeta(envelope, "failed", 1, new { error = ErrorCodes.Unsupported }, 0L), cancellationToken);
            return;
        }

        if ((ProtectionJobTypes.IsProtectionJob(envelope.Type) || Dms.Agent.Core.Identity.Logon.LogonJobTypes.IsLogonJob(envelope.Type)) && _signatureBypassActive())
        {
            // F-02: with DMS_SIGNATURE_BYPASS nothing proves who sent the command, so freeze, thaw, uninstall and power commands are refused.
            // The same goes for the sign-in component (a credential provider runs inside the Windows sign-in screen).
            var refused = new Dictionary<string, object?>
            {
                ["error_code"] = "unauthorized",
                ["message"] = "Protection jobs are refused while DMS_SIGNATURE_BYPASS is enabled, because the command signature was not checked.",
            };
            await PostResultAsync(envelope.CommandId, "failed", 1, refused, BuildResultMeta(envelope, "failed", 1, refused, 0L), cancellationToken);
            return;
        }

        // Software and scripts run one at a time on this device: the jobs of the check-in loop used to be sequential anyway, and the tasks of a
        // maintenance window now run beside that loop. Installers, package folders and script folders do not like to run side by side, so a job
        // that arrives while a window is running tasks is answered with a transient failure, which the server retries later. (The check-in
        // loop is never made to wait for a window.)
        bool gated = ProtectionJobTypes.MaintenanceTaskTypes.Contains(envelope.Type);
        if (gated && !await _softwareGate.WaitAsync(0, cancellationToken))
        {
            var busy = new Dictionary<string, object?>
            {
                ["error"] = ErrorCodes.Transient,
                ["message"] = "A maintenance window is running tasks on this device; the job is retried later.",
            };
            await PostResultAsync(envelope.CommandId, "failed", 1, busy, BuildResultMeta(envelope, "failed", 1, busy, 0L), cancellationToken);
            return;
        }

        if (cancellationToken.IsCancellationRequested)
        {
            // The agent is stopping (or updating itself) before the job even started: nothing ran, so the server is asked to send it again.
            if (gated)
            {
                _softwareGate.Release();
            }

            var notRun = new Dictionary<string, object?>
            {
                ["error"] = ErrorCodes.Transient,
                ["message"] = "The agent was stopping or updating itself before this job started; nothing was run. The job is sent again.",
            };
            await PostResultAsync(envelope.CommandId, "failed", 1, notRun, BuildResultMeta(envelope, "failed", 1, notRun, 0L), cancellationToken);
            return;
        }

        var stopwatch = Stopwatch.StartNew();
        (string Status, int ExitCode, object? Result) result;
        try
        {
            result = await RunHandlerWithTimeoutAsync(handler, command, _jobTimeout(envelope.Type), cancellationToken);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            // The job did start and the agent stopped (or updated itself) under it: report it with a plain, distinct code, not "The operation was canceled.".
            var cut = new Dictionary<string, object?>
            {
                ["error"] = ErrorCodes.Interrupted,
                ["message"] = "The agent was stopping or updating itself while this job was running, so the job was interrupted. Check the device and send the job again if needed.",
            };
            await PostResultAsync(envelope.CommandId, "failed", 1, cut, BuildResultMeta(envelope, "failed", 1, cut, stopwatch.ElapsedMilliseconds), cancellationToken);
            return;
        }
        finally
        {
            if (gated)
            {
                _softwareGate.Release();
            }

            stopwatch.Stop();
        }

        if (string.Equals(envelope.Type, "update_agent", StringComparison.OrdinalIgnoreCase) && string.Equals(result.Status, "success", StringComparison.OrdinalIgnoreCase))
        {
            _agentUpdateStaged = true; // the updater was launched: the commands behind this one wait for the new agent
        }

        if (string.Equals(result.Status, JobStatuses.Deferred, StringComparison.Ordinal))
        {
            _replay.Mark(envelope.CommandId, new CommandOutcome(CommandOutcome.Deferred, null, null));
            return; // The handler posts its one result itself, later.
        }

        object? posted = await AddProtectionNoticeAsync(envelope, result.Result, cancellationToken);
        await PostResultAsync(envelope.CommandId, result.Status, result.ExitCode, posted, BuildResultMeta(envelope, result.Status, result.ExitCode, result.Result, stopwatch.ElapsedMilliseconds), cancellationToken);
    }

    /// <summary>
    /// Runs one handler with a time limit. Jobs run one after the other inside the check-in cycle, so a handler that never returns (a hung probe,
    /// a child process that does not end, a blocking call that ignores the token) used to stop every later command and the check-in itself.
    /// At the limit the token is cancelled, the handler is abandoned (it may still be winding down in the background) and the job fails with
    /// <c>E_JOB_TIMEOUT</c>, so its result is posted and the next command runs.
    /// </summary>
    private async Task<(string Status, int ExitCode, object? Result)> RunHandlerWithTimeoutAsync(
        IJobHandler handler, SignedCommandDto command, TimeSpan timeout, CancellationToken cancellationToken)
    {
        using var jobCancellation = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        CancellationToken token = jobCancellation.Token;
        // Task.Run: a handler that blocks its calling thread before its first await must not block the timer below.
        // A child process that the handler started (sc.exe, an installer) is ended when the limit is hit; it is not ended when the service merely stops.
        using var timeoutKill = new CancellationTokenSource();
        Task<(string Status, int ExitCode, object? Result)> run = Task.Run(() =>
        {
            Dms.Agent.Core.Jobs.Handlers.ProcessRunner.KillOnCancel.Value = timeoutKill.Token;
            // A handler that persists privileged content for later (the startup restore manifest) stores the server signature with it.
            SignedCommandContext.Current = command;
            return handler is ISignedCommandJobHandler signedHandler
                ? signedHandler.ExecuteSignedAsync(command, token)
                : handler.ExecuteAsync(command.Envelope, token);
        });

        using var timerCancellation = new CancellationTokenSource();
        Task timer = Task.Delay(timeout, timerCancellation.Token);
        Task finished = await Task.WhenAny(run, timer);
        if (finished == run)
        {
            timerCancellation.Cancel();
            return await run;
        }

        cancellationToken.ThrowIfCancellationRequested();
        jobCancellation.Cancel();
        timeoutKill.Cancel();
        _ = run.ContinueWith(static t => _ = t.Exception, CancellationToken.None, TaskContinuationOptions.OnlyOnFaulted, TaskScheduler.Default);
        _runtime.Log.Warning($"Job {command.Envelope.CommandId} (type {command.Envelope.Type}) did not finish within {timeout.TotalSeconds:0} s and was abandoned.");
        return ("failed", 1, new Dictionary<string, object?>
        {
            ["error"] = ErrorCodes.JobTimeout,
            ["message"] = $"The job did not finish within {(int)timeout.TotalSeconds} seconds and was stopped so that other commands can run.",
        });
    }

    /// <summary>The protection status for <c>collect_diagnostics</c> as plain, sanitized objects; null when the protection engine gives none.</summary>
    private async Task<object?> CollectProtectionForDiagnosticsAsync(CancellationToken cancellationToken)
    {
        Dms.Freeze.Core.Models.ProtectionReport? report = await _runtime.Reports.TryCollectAsync(cancellationToken).ConfigureAwait(false);
        return report is null ? null : Dms.Agent.Core.Diagnostics.DiagnosticsRedactor.SanitizeJson(_runtime.Reports.ToJson(report));
    }

    /// <summary>How long a job of this type may run. Quick read-only jobs get a short limit, software and script jobs (installers, downloads) a long one.</summary>
    internal static TimeSpan DefaultJobTimeout(string jobType)
    {
        if (ShortJobTypes.Contains(jobType))
        {
            return TimeSpan.FromMinutes(2);
        }

        if (string.Equals(jobType, Dms.Agent.Core.Printing.PrintSyncHandler.Type, StringComparison.OrdinalIgnoreCase))
        {
            return TimeSpan.FromMinutes(15);
        }

        if (string.Equals(jobType, Dms.Agent.Core.Diagnostics.CollectDiagnosticsHandler.Type, StringComparison.OrdinalIgnoreCase))
        {
            return TimeSpan.FromSeconds(90); // read only; the handler itself stops at 55 s, this is the safety net
        }

        if (string.Equals(jobType, Dms.Agent.Core.Printing.PrintCaptureHandler.Type, StringComparison.OrdinalIgnoreCase))
        {
            return TimeSpan.FromMinutes(4); // read only; one script run of at most 3 minutes plus the printer list
        }

        return ProtectionJobTypes.MaintenanceTaskTypes.Contains(jobType) ? TimeSpan.FromHours(8) : TimeSpan.FromHours(2);
    }

    private static readonly HashSet<string> ShortJobTypes = new(StringComparer.OrdinalIgnoreCase)
    {
        Dms.Agent.Core.Identity.Logon.LogonJobTypes.Status, "protection_status", "protection_diagnostics", "app_control_report", "patch_policy", Dms.Agent.Core.Power.PowerPrepareHandler.Type,
    };

    /// <summary>
    /// Contract section 4, "Changes on a protected device": software jobs, <c>run_command</c> and <c>update_agent</c> keep their behaviour,
    /// but while the current session is protected (and not in maintenance) their result says that the change is discarded at the next
    /// restart. The state comes from the cached protection report and is refreshed when it is stale. Never fails the job.
    /// </summary>
    private async Task<object?> AddProtectionNoticeAsync(CommandEnvelopeDto envelope, object? result, CancellationToken cancellationToken)
    {
        if (result is null || !ProtectionJobTypes.NoticeJobTypes.Contains(envelope.Type))
        {
            return result;
        }

        try
        {
            ProtectionSnapshot snapshot = await _runtime.Reports.GetSnapshotAsync(_noticeMaxAge, cancellationToken);
            if (!snapshot.SystemVolumeChangesDiscarded || snapshot.MaintenanceActive)
            {
                return result;
            }

            if (JsonSerializer.SerializeToNode(result, ApiJson.RequestOptions) is not JsonObject payload)
            {
                return result;
            }

            string state = snapshot.EffectiveState == Dms.Freeze.Core.Models.EffectiveState.Partial ? "partial" : "protected";
            payload["protection_notice"] = JsonSerializer.SerializeToNode(
                new Dictionary<string, object?>
                {
                    ["code"] = "changes_discarded_on_restart",
                    ["effective_state"] = state,
                    ["message"] = state == "partial"
                        ? "Part of this device is protected: changes made on the protected volumes by this job are discarded at the next restart. Run it inside a protection maintenance window to keep it."
                        : "This device is protected: changes made by this job are discarded at the next restart. Run it inside a protection maintenance window to keep it.",
                },
                ApiJson.RequestOptions);
            return payload;
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            _runtime.Log.Warning("The protection state could not be determined for a protection_notice.", ex);
            return result;
        }
    }

    /// <summary>
    /// Checks the signature of a command that was persisted (a maintenance run continuing after a restart). <c>true</c>: valid. <c>false</c>: the
    /// signature does not verify. Failing to fetch the keyset throws, which the caller treats as "cannot be checked yet" and retries.
    /// </summary>
    private async Task<bool> VerifyPersistedCommandAsync(SignedCommandDto command, CancellationToken cancellationToken)
    {
        _resumeVerifier.UpdateKeys(await _api.GetKeysetAsync(cancellationToken));
        try
        {
            _resumeVerifier.VerifySignatureOnly(command);
        }
        catch (InvalidOperationException ex)
        {
            _runtime.Log.Warning($"A persisted command failed verification ({ex.Message}).");
            return false;
        }

        // Signed for this device? A persisted command that was signed for another one is not ours to run.
        if (_api.CurrentDeviceId is { } deviceId && !CommandEnvelopeVerifier.DeviceIdsMatch(command.Envelope.DeviceId, deviceId))
        {
            _runtime.Log.Warning("A persisted command was signed for another device.");
            return false;
        }

        return true;
    }

    internal static Dictionary<string, object?> BuildResultMeta(CommandEnvelopeDto envelope, string status, int exitCode, object? result, long durationMs)
    {
        // The hash is taken over the result with secret fields masked: a protection report may carry the engine's recovery key.
        string serialized = ProtectionLogRedactor.Sanitize(SerializeForHash(result));
        var rollbackHint = InferRollbackHint(envelope, result, status);

        return new Dictionary<string, object?>(StringComparer.OrdinalIgnoreCase)
        {
            ["execution_duration_ms"] = durationMs,
            ["stdout_sha256"] = ComputeSha256Hex(ExtractText(result, "stdout") ?? serialized),
            ["stderr_sha256"] = ComputeSha256Hex(ExtractText(result, "stderr") ?? string.Empty),
            ["rollback_hint"] = rollbackHint,
            ["artifacts"] = ExtractArtifacts(result),
            ["action_token"] = envelope.Payload.GetValueOrDefault("action_token"),
            ["idempotency_key"] = $"{envelope.CommandId}:{envelope.Sequence}:{status}:{exitCode}",
        };
    }

    private static object? InferRollbackHint(CommandEnvelopeDto envelope, object? result, string status)
    {
        if (string.Equals(status, "success", StringComparison.OrdinalIgnoreCase))
        {
            return ExtractObject(result, "rollback_hint");
        }

        if (TryGetPayloadDictionary(envelope.Payload, "rollback_payload", out var rollbackPayload))
        {
            return new Dictionary<string, object?>(StringComparer.OrdinalIgnoreCase)
            {
                ["possible"] = true,
                ["job_type"] = envelope.Payload.GetValueOrDefault("rollback_job_type") ?? envelope.Type,
                ["payload"] = rollbackPayload,
            };
        }

        if (TryGetPayloadString(envelope.Payload, "rollback_command", out var rollbackCommand))
        {
            return new Dictionary<string, object?>(StringComparer.OrdinalIgnoreCase)
            {
                ["possible"] = true,
                ["job_type"] = "run_command",
                ["payload"] = new Dictionary<string, object?> { ["command"] = rollbackCommand },
            };
        }

        return new Dictionary<string, object?>(StringComparer.OrdinalIgnoreCase)
        {
            ["possible"] = false,
            ["reason"] = "No rollback payload was supplied with the original command.",
        };
    }

    private static IReadOnlyList<Dictionary<string, object?>> ExtractArtifacts(object? result)
    {
        object? artifacts = ExtractObject(result, "artifacts");
        if (artifacts is IReadOnlyList<Dictionary<string, object?>> typed)
        {
            return typed;
        }

        if (artifacts is IEnumerable<object?> sequence)
        {
            return sequence
                .OfType<Dictionary<string, object?>>()
                .ToList();
        }

        return [];
    }

    private static string? ExtractText(object? source, string propertyName)
    {
        object? value = ExtractObject(source, propertyName);
        return value?.ToString();
    }

    private static object? ExtractObject(object? source, string propertyName)
    {
        if (source is null)
        {
            return null;
        }

        if (source is IDictionary<string, object?> dict && dict.TryGetValue(propertyName, out var dictValue))
        {
            return dictValue;
        }

        var property = source.GetType().GetProperty(propertyName);
        return property?.GetValue(source);
    }

    private static bool TryGetPayloadString(IReadOnlyDictionary<string, object?> payload, string key, out string value)
    {
        value = string.Empty;
        if (!payload.TryGetValue(key, out var raw) || raw is null)
        {
            return false;
        }

        value = raw.ToString() ?? string.Empty;
        return !string.IsNullOrWhiteSpace(value);
    }

    private static bool TryGetPayloadDictionary(IReadOnlyDictionary<string, object?> payload, string key, out Dictionary<string, object?> value)
    {
        value = new Dictionary<string, object?>(StringComparer.OrdinalIgnoreCase);
        if (!payload.TryGetValue(key, out var raw) || raw is null)
        {
            return false;
        }

        if (raw is Dictionary<string, object?> dict)
        {
            value = dict;
            return true;
        }

        if (raw is JsonElement json && json.ValueKind == JsonValueKind.Object)
        {
            value = JsonSerializer.Deserialize<Dictionary<string, object?>>(json.GetRawText()) ?? value;
            return value.Count > 0;
        }

        return false;
    }

    private static string SerializeForHash(object? value)
    {
        if (value is null)
        {
            return string.Empty;
        }

        try
        {
            return JsonSerializer.Serialize(value);
        }
        catch
        {
            return value.ToString() ?? string.Empty;
        }
    }

    private static string ComputeSha256Hex(string value)
    {
        byte[] bytes = SHA256.HashData(Encoding.UTF8.GetBytes(value));
        return Convert.ToHexString(bytes).ToLowerInvariant();
    }

    /// <summary>Runs maintenance tasks through the registered handlers, in this process, for the job types contract 4.1 allows.</summary>
    private sealed class MaintenanceTaskExecutor(JobProcessor owner) : IMaintenanceTaskExecutor
    {
        public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(
            string jobType, Dictionary<string, object?> payload, string commandId, string deviceId, CancellationToken cancellationToken)
        {
            if (!ProtectionJobTypes.MaintenanceTaskTypes.Contains(jobType) || !owner._handlers.TryGetValue(jobType, out IJobHandler? handler))
            {
                return ("failed", 1, new { error = ErrorCodes.Unsupported, message = $"'{jobType}' cannot run as a maintenance task." });
            }

            var envelope = new CommandEnvelopeDto
            {
                Schema = "dms.command.v1",
                CommandId = commandId,
                DeviceId = deviceId,
                Type = jobType,
                Payload = payload,
            };

            // One software job at a time on this device (see ExecuteVerifiedAsync): a task waits for a running job instead of running beside it.
            await owner._softwareGate.WaitAsync(cancellationToken);
            try
            {
                return await handler.ExecuteAsync(envelope, cancellationToken);
            }
            finally
            {
                owner._softwareGate.Release();
            }
        }
    }

    /// <summary>Posts the final result of a native install with the same evidence fields as any other job result.</summary>
    private sealed class NativeInstallResultSink(JobProcessor owner) : INativeInstallResultSink
    {
        public Task PostAsync(NativeInstallJob job, string status, int exitCode, Dictionary<string, object?> result, CancellationToken cancellationToken)
        {
            CommandEnvelopeDto envelope = job.GetSignedCommand().Envelope;
            long durationMs = (long)Math.Max(0, (job.UpdatedAt - job.StartedAt).TotalMilliseconds);
            return owner.PostResultAsync(job.CommandId, status, exitCode, result, BuildResultMeta(envelope, status, exitCode, result, durationMs), cancellationToken);
        }
    }

    /// <summary>Posts the final result of an imaging job with the same evidence fields as any other job result.</summary>
    private sealed class ImagingResultSink(JobProcessor owner) : Dms.Agent.Core.Imaging.IImagingResultSink
    {
        public Task PostAsync(Dms.Agent.Core.Imaging.ImagingJob job, string status, int exitCode, Dictionary<string, object?> result, CancellationToken cancellationToken)
        {
            CommandEnvelopeDto envelope = JsonSerializer.Deserialize<CommandEnvelopeDto>(job.Envelope.GetRawText()) ?? new CommandEnvelopeDto();
            long durationMs = (long)Math.Max(0, (DateTimeOffset.UtcNow - job.StartedAt).TotalMilliseconds);
            return owner.PostResultAsync(job.CommandId, status, exitCode, result, BuildResultMeta(envelope, status, exitCode, result, durationMs), cancellationToken);
        }
    }

    /// <summary>Posts the final result of a maintenance run with the same evidence fields as any other job result.</summary>
    private sealed class MaintenanceResultSink(JobProcessor owner) : IMaintenanceResultSink
    {
        public Task PostAsync(MaintenanceState state, string status, int exitCode, Dictionary<string, object?> result, CancellationToken cancellationToken)
        {
            CommandEnvelopeDto envelope = state.GetSignedCommand().Envelope;
            DateTimeOffset end = state.FinishedAt ?? DateTimeOffset.UtcNow;
            long durationMs = (long)Math.Max(0, (end - (state.StartedAt ?? state.CreatedAt)).TotalMilliseconds);
            return owner.PostResultAsync(
                state.CommandId, status, exitCode, result, BuildResultMeta(envelope, status, exitCode, result, durationMs), cancellationToken);
        }
    }
}
