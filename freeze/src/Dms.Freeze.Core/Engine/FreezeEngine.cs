using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Events;
using Dms.Freeze.Core.Exclusions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Reporting;
using Dms.Freeze.Core.Security;

namespace Dms.Freeze.Core.Engine;

/// <summary>
/// The protection engine: owns the requested mode, the state machine, persistence, events, recovery and the provider.
/// <para>
/// Design rules:
/// <list type="bullet">
/// <item>The requested mode is configuration; the effective state is computed from provider readback only.</item>
/// <item>"Request accepted and next session verified" is reported separately from "effective now".</item>
/// <item>All mutations are serialised, work on a clone of the state and commit it atomically (A/B slots) afterwards; a failure
/// leaves the previous state untouched and the reconcile loop restores the provider to it.</item>
/// <item>A corrupt state file never disables protection: the engine reports <c>error</c>, leaves the provider alone and refuses
/// mutations until an operator explicitly recovers.</item>
/// <item>Successful commands are remembered by <c>command_id</c> and replayed, never executed twice.</item>
/// </list>
/// </para>
/// </summary>
public sealed partial class FreezeEngine
{
    public const int ApiVersion = 1;

    private readonly EngineDependencies _deps;
    private readonly FreezeEngineOptions _options;
    private readonly IClock _clock;
    private readonly ExclusionPolicy _policy;
    private readonly ExclusionPlanner _planner;
    private readonly ProviderSelector _selector;
    private readonly SemaphoreSlim _mutex = new(1, 1);
    private readonly object _cacheLock = new();
    private readonly Dictionary<string, DateTimeOffset> _eventThrottle = new();
    private readonly Dictionary<string, DateTime> _committedStamps = new(StringComparer.OrdinalIgnoreCase);

    private SlotFileStore<EngineState> _stateStore = null!;
    private EventStore _events = null!;
    private RecoverySecretStore _secrets = null!;
    private RecoveryService _recovery = null!;
    private LocalAuthService _auth = null!;

    private volatile EngineState _state = new();
    private volatile bool _stateCorrupt;
    private volatile bool _stateSpaceUnavailable;
    private volatile bool _initialised;
    private IReadOnlyList<string> _stateProblems = Array.Empty<string>();

    private ProviderState? _cachedProviderState;
    private DateTimeOffset _cachedProviderStateAt;
    private string _cachedProviderStateKey = string.Empty;
    private SystemFacts? _cachedFacts;
    private DateTimeOffset _cachedFactsAt;
    private IReadOnlyDictionary<string, string>? _cachedBitLocker;
    private DateTimeOffset _cachedBitLockerAt;
    private bool _bitLockerCached;

    public FreezeEngine(EngineDependencies dependencies)
    {
        _deps = dependencies;
        _options = dependencies.Options;
        _clock = dependencies.Clock;
        _policy = new ExclusionPolicy(dependencies.Platform, dependencies.FileSystem);
        _planner = new ExclusionPlanner(_policy, dependencies.Platform, dependencies.FileSystem);
        _selector = new ProviderSelector(dependencies.Providers);
    }

    private static readonly AsyncLocal<string?> CurrentActor = new();

    /// <summary>
    /// Attaches the identity of a local API caller (for example <c>CONTOSO\bob (Administrator)</c>) to every event the engine writes
    /// while the returned scope is open, as <c>details.actor</c>. This is the audit trail of who asked for a change.
    /// </summary>
    public static IDisposable BeginActorScope(string actor)
    {
        string? previous = CurrentActor.Value;
        CurrentActor.Value = actor;
        return new ActorScope(previous);
    }

    private sealed class ActorScope : IDisposable
    {
        private readonly string? _previous;

        public ActorScope(string? previous) => _previous = previous;

        public void Dispose() => CurrentActor.Value = _previous;
    }

    /// <summary>The current committed state. Treat as read-only; it is replaced (never mutated) on every commit.</summary>
    public EngineState State => _state;

    /// <summary>True when the state file was found corrupt at startup (mutations are refused until recovery).</summary>
    public bool IsStateCorrupt => _stateCorrupt;

    public IReadOnlyList<string> StateProblems => _stateProblems;

    public bool IsPasswordConfigured => _auth?.IsPasswordConfigured ?? false;

    /// <summary>True when the state space could not be attached at start: the engine refuses every change (fail closed).</summary>
    public bool IsStateSpaceUnavailable => _stateSpaceUnavailable;

    public EngineLayout Layout => _deps.Layout;

    public string Version => _deps.Version;

    /// <summary>Modes this build can enforce (<c>thawed_locked</c> / <c>audit_only</c> need their collaborators).</summary>
    public IReadOnlyList<string> SupportedModes
    {
        get
        {
            var modes = new List<string> { "frozen", "thawed", "thawed_restarts", "maintenance", "emergency_recovery" };
            if (_deps.SessionRestrictor is not null)
            {
                modes.Add("thawed_locked");
            }

            if (_deps.ChangeAuditor is not null)
            {
                modes.Add("audit_only");
            }

            return modes;
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Initialisation
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>Creates the data directories, loads (or creates) the state, the recovery secret and the auth records.</summary>
    public async Task InitializeAsync(CancellationToken cancellationToken)
    {
        await _mutex.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            if (_initialised)
            {
                return;
            }

            if (_deps.StateSpace is { IsUnavailable: true } unavailable)
            {
                InitializeDegraded(unavailable);
                return;
            }

            _deps.Layout.EnsureCreated(_deps.FileSecurity);
            _events = new EventStore(_deps.Layout.EventsDirectory, _clock) { ActorProvider = () => CurrentActor.Value };
            _stateStore = new SlotFileStore<EngineState>(_deps.Layout.StateDirectory, "state", _clock);

            SlotLoadResult<EngineState> loaded = _stateStore.Load();
            switch (loaded.Status)
            {
                case SlotLoadStatus.Ok:
                    _state = loaded.Value!;
                    _stateProblems = loaded.Problems;
                    if (loaded.RecoveredFromBackup)
                    {
                        _events.Append("state_slot_recovered", EventSeverity.Warning, new Dictionary<string, object?>
                        {
                            ["slot"] = loaded.Slot,
                            ["sequence"] = loaded.Sequence,
                            ["problems"] = loaded.Problems.ToArray(),
                        });
                    }

                    break;

                case SlotLoadStatus.Empty:
                    {
                        var fresh = new EngineState { InstallId = Guid.NewGuid().ToString(), CreatedAt = _clock.UtcNow, UpdatedAt = _clock.UtcNow };
                        fresh.StateRevision = _stateStore.NextSequence;
                        _stateStore.Write(fresh);
                        _state = fresh;
                        break;
                    }

                default:
                    // Never reinitialise silently: leave the provider alone and report the problem.
                    _stateCorrupt = true;
                    _stateProblems = loaded.Problems;
                    _state = new EngineState { InstallId = "unknown", CreatedAt = _clock.UtcNow, UpdatedAt = _clock.UtcNow };
                    _events.Append("state_corrupt", EventSeverity.Critical, new Dictionary<string, object?>
                    {
                        ["problems"] = loaded.Problems.ToArray(),
                        ["action"] = "provider configuration left untouched; mutations refused until recovery",
                    });
                    break;
            }

            _secrets = new RecoverySecretStore(_deps.Layout.SecretsDirectory, _deps.SecretProtector, _deps.FileSecurity, _clock);
            _secrets.EnsureCreated();
            if (_secrets.WasRegenerated)
            {
                _events.Append("recovery_secret_regenerated", EventSeverity.Critical, new Dictionary<string, object?>
                {
                    ["reason"] = "the stored recovery secret could not be unprotected; a new one will be delivered to the server",
                });
            }

            void Audit(string type, EventSeverity severity, IReadOnlyDictionary<string, object?> details) => _events.Append(type, severity, details);
            _recovery = new RecoveryService(
                new SlotFileStore<RecoveryState>(_deps.Layout.SecretsDirectory, "recovery-state", _clock), _secrets, _clock, Audit);
            _auth = new LocalAuthService(
                new SlotFileStore<LocalAuthRecord>(_deps.Layout.SecretsDirectory, "local-auth", _clock), _clock, Audit);

            _initialised = true;
        }
        finally
        {
            _mutex.Release();
        }

        await FlushDurabilityAsync(cancellationToken).ConfigureAwait(false);
    }

    /// <summary>
    /// The state space could not be attached, so the engine's state directories (junctions into it) lead nowhere. The engine does not open them and
    /// does not create new state next to them (a fresh identity or recovery secret would be delivered to the server and lost at the next restart):
    /// it keeps a scratch event store outside the data root, reports <c>state_space_unavailable</c> (critical) and refuses every change.
    /// </summary>
    private void InitializeDegraded(Providers.Native.StateSpaceInfo unavailable)
    {
        string scratch = _deps.Layout.Root.TrimEnd('\\') + ".unavailable";
        _events = new EventStore(Path.Combine(scratch, "events"), _clock) { ActorProvider = () => CurrentActor.Value };
        _stateCorrupt = true;
        _stateSpaceUnavailable = true;
        _stateProblems = [unavailable.Detail ?? "the state space is unavailable"];
        _state = new EngineState { InstallId = "unknown", CreatedAt = _clock.UtcNow, UpdatedAt = _clock.UtcNow };
        _events.Append("state_space_unavailable", EventSeverity.Critical, new Dictionary<string, object?>
        {
            ["detail"] = unavailable.Detail,
            ["path"] = unavailable.Path,
            ["action"] = "the engine's and the agent's state are not reachable; every change is refused until the state space can be attached (restart the service or the computer)",
        });
        _initialised = true;
    }

    private void EnsureInitialised()
    {
        if (!_initialised)
        {
            throw new InvalidOperationException("The engine has not been initialised.");
        }
    }

    /// <summary>Everything that needs the engine's secrets and records refuses while the state space is unavailable (they do not exist then).</summary>
    private void RequireOperational()
    {
        if (_stateSpaceUnavailable)
        {
            throw new FreezeException(ErrorCodes.StateConflict,
                "The state space could not be attached, so the engine's state is not reachable and this operation is refused: " + string.Join("; ", _stateProblems),
                new Dictionary<string, object?> { ["reason"] = "state_space_unavailable" });
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Mutation plumbing (serialisation, clone-and-commit, idempotency, durability)
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>Per-mutation context: the working copy of the state and work to run after the commit.</summary>
    private sealed class MutationContext
    {
        public MutationContext(EngineState state) => State = state;

        public EngineState State { get; }

        public List<Func<CancellationToken, Task>> AfterCommit { get; } = new();
    }

    private async Task<TResult> ExecuteAsync<TResult>(
        string op,
        string? commandId,
        bool recoverFromCorruptState,
        Func<MutationContext, Task<TResult>> body,
        CancellationToken cancellationToken)
        where TResult : MutationResult
    {
        EnsureInitialised();
        await _mutex.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            if (!string.IsNullOrWhiteSpace(commandId))
            {
                CommandRecord? known = _state.RecentCommands.FirstOrDefault(c => string.Equals(c.CommandId, commandId, StringComparison.OrdinalIgnoreCase));
                if (known is not null)
                {
                    TResult? replay = FreezeJson.Deserialize<TResult>(known.ResultJson);
                    if (replay is not null)
                    {
                        replay.Replayed = true;
                        return replay;
                    }
                }
            }

            if (_stateCorrupt)
            {
                if (_stateSpaceUnavailable)
                {
                    throw new FreezeException(ErrorCodes.StateConflict,
                        "The state space could not be attached, so the engine's state is not reachable and no change is accepted: " + string.Join("; ", _stateProblems),
                        new Dictionary<string, object?> { ["reason"] = "state_space_unavailable" });
                }

                if (!recoverFromCorruptState)
                {
                    throw new FreezeException(ErrorCodes.StateConflict,
                        "The engine state file is corrupt, so no change is accepted. The provider configuration was left untouched. "
                        + "Repeat the command with recover_from_corrupt_state=true to start from a clean state (the damaged files are kept).");
                }

                RecoverFromCorruption();
            }

            var context = new MutationContext(_state.Clone());
            TResult result;
            try
            {
                result = await body(context).ConfigureAwait(false);
            }
            catch
            {
                await FlushDurabilityAsync(CancellationToken.None).ConfigureAwait(false);
                throw;
            }

            if (!string.IsNullOrWhiteSpace(commandId))
            {
                RememberCommand(context.State, commandId, op, result);
            }

            await CommitAsync(context.State, cancellationToken).ConfigureAwait(false);
            InvalidateProviderCache();

            foreach (var after in context.AfterCommit)
            {
                try
                {
                    await after(cancellationToken).ConfigureAwait(false);
                }
                catch (Exception ex) when (ex is not OperationCanceledException)
                {
                    _events.Append("error", EventSeverity.Warning, new Dictionary<string, object?>
                    {
                        ["operation"] = op,
                        ["message"] = $"post-commit step failed: {ex.Message}",
                    });
                }
            }

            await FlushDurabilityAsync(cancellationToken).ConfigureAwait(false);
            return result;
        }
        finally
        {
            _mutex.Release();
        }
    }

    /// <summary>Persists a working state, makes it the current one and keeps it durable even if the filter is already active.</summary>
    private async Task CommitAsync(EngineState working, CancellationToken cancellationToken)
    {
        working.StateRevision = _stateStore.NextSequence;
        working.UpdatedAt = _clock.UtcNow;
        PruneCommands(working);
        _stateStore.Write(working);
        _state = working;
        await EnsureDurableAsync(DurablePaths(), cancellationToken).ConfigureAwait(false);
    }

    private void RememberCommand<TResult>(EngineState working, string commandId, string op, TResult result)
    {
        working.RecentCommands.RemoveAll(c => string.Equals(c.CommandId, commandId, StringComparison.OrdinalIgnoreCase));
        working.RecentCommands.Add(new CommandRecord
        {
            CommandId = commandId,
            Op = op,
            At = _clock.UtcNow,
            ResultJson = FreezeJson.Serialize(Redact(result)),
        });

        // A command with a command id comes from the DMS server (through the agent).
        working.OperatingMode = "managed";
    }

    /// <summary>The remembered copy of a result must not contain bearer tokens.</summary>
    private static object? Redact<TResult>(TResult result)
    {
        if (result is RecoveryRedeemResult redeem)
        {
            return new RecoveryRedeemResult
            {
                Purpose = redeem.Purpose,
                Accepted = redeem.Accepted,
                Effect = redeem.Effect,
                SessionToken = null,
                SessionExpiresAt = redeem.SessionExpiresAt,
                RequestedMode = redeem.RequestedMode,
                NextSessionVerified = redeem.NextSessionVerified,
                RestartRequired = redeem.RestartRequired,
                Restart = redeem.Restart,
            };
        }

        return result;
    }

    private void PruneCommands(EngineState working)
    {
        DateTimeOffset cutoff = _clock.UtcNow - _options.CommandRetention;
        working.RecentCommands.RemoveAll(c => c.At < cutoff);
        int excess = working.RecentCommands.Count - _options.MaxRecentCommands;
        if (excess > 0)
        {
            working.RecentCommands.RemoveRange(0, excess);
        }
    }

    private void RecoverFromCorruption()
    {
        _stateStore.QuarantineCorrupt();
        var fresh = new EngineState { InstallId = Guid.NewGuid().ToString(), CreatedAt = _clock.UtcNow, UpdatedAt = _clock.UtcNow };
        _state = fresh;
        _stateCorrupt = false;
        _events.Append("state_recovered", EventSeverity.Warning, new Dictionary<string, object?>
        {
            ["note"] = "the corrupt state files were kept next to the new state; the engine starts without a requested mode",
        });
    }

    /// <summary>
    /// While the write filter is active and this process's own directories are not yet excluded in the CURRENT session, writes would
    /// land in the overlay and vanish at the next restart. In that situation the written files are committed through the provider.
    /// When the exclusions are effective (the normal case) this does nothing.
    /// </summary>
    private async Task EnsureDurableAsync(IEnumerable<string?> paths, CancellationToken cancellationToken)
    {
        try
        {
            List<string> existing = paths
                .Where(p => !string.IsNullOrEmpty(p) && File.Exists(p))
                .Select(p => p!)
                .Distinct(StringComparer.OrdinalIgnoreCase)
                .ToList();

            // A file that was committed in its current form (same last write time) does not need to be committed again.
            lock (_committedStamps)
            {
                existing = existing
                    .Where(p => !_committedStamps.TryGetValue(p, out DateTime stamp) || stamp != File.GetLastWriteTimeUtc(p))
                    .ToList();
            }

            if (existing.Count == 0)
            {
                return;
            }

            ProviderSelection selection = await _selector.SelectAsync(PreferredProvider(_state), cancellationToken).ConfigureAwait(false);
            if (selection.Active is null)
            {
                return;
            }

            ProviderState? provider = await GetCachedProviderStateAsync(selection.Active, refresh: false, cancellationToken).ConfigureAwait(false);
            if (provider is null || provider.Outcome == ProbeOutcome.Failed || provider.FilterCurrent != true)
            {
                return;
            }

            var failed = new List<string>();
            string? failure = null;
            foreach (string path in existing)
            {
                string drive = path[..2].ToUpperInvariant();
                if (provider.FindVolume(drive)?.ProtectedCurrent != true || ExclusionMatcher.IsCovered(path, provider.Exclusions.FilesCurrent))
                {
                    continue;
                }

                // A provider that keeps this directory durable without a commit (the vhdx provider: a junction into the host volume) needs none; and it could not do one.
                if (selection.Active.CanPersistEngineData(path))
                {
                    continue;
                }

                DateTime stamp = File.GetLastWriteTimeUtc(path);
                ProviderOpResult result = await selection.Active.CommitFileAsync(drive + path[2..], cancellationToken).ConfigureAwait(false);
                if (result.Success)
                {
                    lock (_committedStamps)
                    {
                        _committedStamps[path] = stamp;
                    }
                }
                else
                {
                    failed.Add(path);
                    failure ??= result.Message;
                }
            }

            // One event per pass for all files, not one per file.
            if (failed.Count > 0)
            {
                EmitThrottled("state_commit_failed", EventSeverity.Warning, TimeSpan.FromMinutes(10), new Dictionary<string, object?>
                {
                    ["path"] = failed[0],
                    ["paths"] = failed,
                    ["error"] = failure,
                });
            }
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            EmitThrottled("state_commit_failed", EventSeverity.Warning, TimeSpan.FromMinutes(10), new Dictionary<string, object?>
            {
                ["error"] = ex.Message,
            });
        }
    }

    private Task FlushDurabilityAsync(CancellationToken cancellationToken) => EnsureDurableAsync(DurablePaths(), cancellationToken);

    /// <summary>
    /// Every file whose loss on a restart would hurt: the state slot just written, the event and acknowledgement files and everything
    /// in the secrets directory (recovery challenges and lockout, the local password record and its lockout, the recovery key).
    /// </summary>
    private IEnumerable<string?> DurablePaths()
    {
        yield return _stateStore?.LastWrittenPath;
        yield return _events?.EventsPath;
        yield return _events?.AcksPath;

        string secrets = _deps.Layout.SecretsDirectory;
        if (Directory.Exists(secrets))
        {
            foreach (string file in Directory.EnumerateFiles(secrets))
            {
                if (!file.EndsWith(".tmp", StringComparison.OrdinalIgnoreCase) && !file.Contains(".corrupt-", StringComparison.OrdinalIgnoreCase))
                {
                    yield return file;
                }
            }
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Events
    // ------------------------------------------------------------------------------------------------------------

    private void Emit(string type, EventSeverity severity, IReadOnlyDictionary<string, object?>? details = null) =>
        _events.Append(type, severity, details);

    /// <summary>Emits an event at most once per <paramref name="window"/> per type (keeps loops from flooding the store).</summary>
    private void EmitThrottled(string type, EventSeverity severity, TimeSpan window, IReadOnlyDictionary<string, object?>? details = null)
    {
        DateTimeOffset now = _clock.UtcNow;
        lock (_eventThrottle)
        {
            if (_eventThrottle.TryGetValue(type, out DateTimeOffset last) && now - last < window)
            {
                return;
            }

            _eventThrottle[type] = now;
        }

        _events.Append(type, severity, details);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Provider access helpers
    // ------------------------------------------------------------------------------------------------------------

    private static string PreferredProvider(EngineState state) => state.Configuration?.Provider ?? ProviderSelector.Auto;

    /// <summary>Volumes to read from the provider: configured ones, drives of file exclusions, the engine's own drive.</summary>
    private IReadOnlyList<string> VolumesToRead(ProtectionConfiguration? configuration)
    {
        var drives = new List<string>();
        foreach (VolumeConfig v in configuration?.Volumes ?? new List<VolumeConfig>())
        {
            drives.Add(v.Volume.ToUpperInvariant());
        }

        string layoutDrive = Path.GetPathRoot(_deps.Layout.Root)?.TrimEnd('\\') ?? _deps.Platform.SystemDrive;
        drives.Add(layoutDrive.ToUpperInvariant());
        if (drives.Count == 1)
        {
            drives.Add(_deps.Platform.SystemDrive.ToUpperInvariant());
        }

        return drives.Where(d => d.Length == 2 && d[1] == ':').Distinct().OrderBy(d => d, StringComparer.Ordinal).ToList();
    }

    private async Task<ProviderState?> GetCachedProviderStateAsync(IProtectionProvider provider, bool refresh, CancellationToken cancellationToken)
    {
        IReadOnlyList<string> volumes = VolumesToRead(_state.Configuration);
        string key = provider.Id + "|" + string.Join(',', volumes);
        lock (_cacheLock)
        {
            if (!refresh && _cachedProviderState is not null && key == _cachedProviderStateKey
                && _clock.UtcNow - _cachedProviderStateAt < _options.ProviderStateCacheDuration)
            {
                return _cachedProviderState;
            }
        }

        ProviderState state = await provider.ReadStateAsync(volumes, cancellationToken).ConfigureAwait(false);
        lock (_cacheLock)
        {
            _cachedProviderState = state;
            _cachedProviderStateAt = _clock.UtcNow;
            _cachedProviderStateKey = key;
        }

        return state;
    }

    private void InvalidateProviderCache()
    {
        lock (_cacheLock)
        {
            _cachedProviderState = null;
        }
    }

    /// <summary>A fresh read, never from the cache (used for verification after a mutation).</summary>
    private async Task<ProviderState> ReadFreshAsync(IProtectionProvider provider, IReadOnlyCollection<string> volumes, CancellationToken cancellationToken)
    {
        InvalidateProviderCache();
        ProviderState state = await provider.ReadStateAsync(volumes, cancellationToken).ConfigureAwait(false);
        lock (_cacheLock)
        {
            _cachedProviderState = state;
            _cachedProviderStateAt = _clock.UtcNow;
            _cachedProviderStateKey = provider.Id + "|" + string.Join(',', VolumesToRead(_state.Configuration));
        }

        return state;
    }

    private async Task<SystemFacts> GetFactsAsync(CancellationToken cancellationToken)
    {
        lock (_cacheLock)
        {
            if (_cachedFacts is not null && _clock.UtcNow - _cachedFactsAt < TimeSpan.FromSeconds(30))
            {
                return _cachedFacts;
            }
        }

        SystemFacts facts = await _deps.SystemInfo.GetFactsAsync(cancellationToken).ConfigureAwait(false);
        lock (_cacheLock)
        {
            _cachedFacts = facts;
            _cachedFactsAt = _clock.UtcNow;
        }

        return facts;
    }

    private async Task<IReadOnlyDictionary<string, string>?> GetBitLockerAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken)
    {
        lock (_cacheLock)
        {
            if (_bitLockerCached && _clock.UtcNow - _cachedBitLockerAt < _options.BitLockerCacheDuration)
            {
                return _cachedBitLocker;
            }
        }

        IReadOnlyDictionary<string, string>? result = null;
        if (_deps.SystemInfo.IsProcessElevated())
        {
            result = await _deps.SystemInfo.GetBitLockerAsync(volumes, cancellationToken).ConfigureAwait(false);
        }

        lock (_cacheLock)
        {
            _cachedBitLocker = result;
            _cachedBitLockerAt = _clock.UtcNow;
            _bitLockerCached = true;
        }

        return result;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Hello, events, acknowledgements
    // ------------------------------------------------------------------------------------------------------------

    public HelloResult Hello(int maxRequestBytes, IReadOnlyList<string> operations)
    {
        EnsureInitialised();
        return new HelloResult
        {
            Version = _deps.Version,
            ApiVersion = ApiVersion,
            InstallId = _state.InstallId,
            OperatingMode = _state.OperatingMode,
            Operations = operations.ToList(),
            MaxRequestBytes = maxRequestBytes,
            PasswordConfigured = _auth?.IsPasswordConfigured ?? false,
            SupportedModes = SupportedModes.ToList(),
        };
    }

    /// <summary>Number of events the server has not acknowledged yet.</summary>
    public int UnackedEventCount
    {
        get
        {
            EnsureInitialised();
            return _events.UnackedCount;
        }
    }

    public IReadOnlyList<EventListItem> GetEvents(GetEventsRequest request)
    {
        EnsureInitialised();
        return _events.GetRecent(Math.Clamp(request.Limit, 1, 1000), request.IncludeAcked)
            .Select(e => new EventListItem { Event = e, Acked = _events.IsAcked(e.Id) })
            .ToList();
    }

    public async Task<AckEventsResult> AckEventsAsync(AckEventsRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        RequireOperational();
        if (request.Ids is null || request.Ids.Count == 0)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "ids must list at least one event id.");
        }

        if (request.Ids.Count > 1000)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "At most 1000 event ids can be acknowledged per call.");
        }

        int acked = _events.Ack(request.Ids);
        await FlushDurabilityAsync(cancellationToken).ConfigureAwait(false);
        return new AckEventsResult { Acked = acked, Remaining = _events.UnackedCount };
    }

    public async Task<AckRecoveryKeyResult> AckRecoveryKeyAsync(AckRecoveryKeyRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        RequireOperational();
        if (string.IsNullOrWhiteSpace(request.KeyId))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "key_id is required.");
        }

        bool acknowledged = _secrets.Acknowledge(request.KeyId);
        if (!acknowledged)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "key_id does not match the current recovery key.");
        }

        Emit("recovery_key_acknowledged", EventSeverity.Info, new Dictionary<string, object?> { ["key_id"] = request.KeyId });
        await FlushDurabilityAsync(cancellationToken).ConfigureAwait(false);
        return new AckRecoveryKeyResult { Acknowledged = true };
    }

    /// <summary>Authorises an interactive administrator (password or console session token). SYSTEM callers never use this.</summary>
    public void AuthorizeInteractive(string? password, string? sessionToken)
    {
        EnsureInitialised();
        RequireOperational();
        _auth.Authorize(password, sessionToken);
    }

    /// <summary>
    /// Same as <see cref="AuthorizeInteractive"/>, and afterwards makes the password lockout record durable (a failed attempt changes
    /// it) when the write filter is active and the secrets directory is not yet excluded in the current session.
    /// </summary>
    public async Task AuthorizeInteractiveAsync(string? password, string? sessionToken, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        RequireOperational();
        try
        {
            _auth.Authorize(password, sessionToken);
        }
        finally
        {
            await FlushDurabilityAsync(cancellationToken).ConfigureAwait(false);
        }
    }

    /// <summary>Sets the local console password hash (validated: format and at least 100000 iterations).</summary>
    public Task<SetLocalPasswordResult> SetLocalPasswordAsync(SetLocalPasswordRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        RequireOperational();
        return ExecuteAsync("set_local_password", request.CommandId, false, _ =>
        {
            _auth.SetPasswordHash(request.PasswordHash);
            return Task.FromResult(new SetLocalPasswordResult { Configured = true });
        }, cancellationToken);
    }
}
