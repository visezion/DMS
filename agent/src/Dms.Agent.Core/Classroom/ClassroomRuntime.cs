using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Lockdown;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Classroom;

/// <summary>Where the classroom state lives. The lock file must be readable by the signed-in user (the helper reads it) but writable only by SYSTEM and administrators.</summary>
public sealed record ClassroomPaths(string StateDirectory, string LockDirectory)
{
    public string StateFile => Path.Combine(StateDirectory, "active.json");

    public string LockFile => Path.Combine(LockDirectory, "lock.json");
}

/// <summary>The content of the lock file the helper shows. Never read from a job directly: it is written by the runtime after validation.</summary>
public sealed class LockFileContent
{
    public string RunId { get; set; } = string.Empty;

    public string Title { get; set; } = "This computer is locked";

    public string Message { get; set; } = string.Empty;

    /// <summary>The helper closes itself at this time even if nobody unlocks (a lock can never outlive its class).</summary>
    public DateTimeOffset ExpiresAt { get; set; }
}

/// <summary>
/// The classroom part of the agent: applies and reverts lab profiles, enforces the kill-list, locks and unlocks screens through the session helper and
/// reports who is signed in. A timer (<see cref="Tick"/>) enforces the kill-list, relaunches the lock helper if a student closes it and reverts a profile
/// whose end time has passed, without needing the server.
/// </summary>
public sealed class ClassroomRuntime : IDisposable
{
    public const int MaxLockMinutes = 8 * 60;
    public static readonly TimeSpan TickInterval = TimeSpan.FromSeconds(3);

    private readonly ClassroomPaths _paths;
    private readonly ClassroomProfileApplier _applier;
    private readonly ProcessEnforcer _enforcer;
    private readonly ILockHelperLauncher _launcher;
    private readonly IWtsApi _wts;
    private readonly Func<DateTimeOffset> _clock;
    private readonly Action<string>? _hardenState;
    private readonly Action<string>? _lockDirAcl;
    private readonly bool _timerEnabled;
    private readonly object _gate = new();
    private Timer? _timer;
    private DateTimeOffset _lastSweep = DateTimeOffset.MinValue;

    public ClassroomRuntime(ClassroomPaths paths, IPolicyRegistry registry, IHostsFile hosts, IProcessCatalog processes, ILockHelperLauncher launcher, IWtsApi wts,
        Func<DateTimeOffset>? clock = null, bool timerEnabled = true, Action<string>? hardenState = null, Action<string>? lockDirAcl = null)
    {
        _paths = paths;
        _applier = new ClassroomProfileApplier(registry, hosts);
        _enforcer = new ProcessEnforcer(processes);
        _launcher = launcher;
        _wts = wts;
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        _timerEnabled = timerEnabled;
        _hardenState = hardenState;
        _lockDirAcl = lockDirAcl;
        Handlers =
        [
            new ClassroomApplyProfileHandler(this),
            new ClassroomRevertProfileHandler(this),
            new ClassroomLockHandler(this),
            new ClassroomUnlockHandler(this),
            new ClassroomReportHandler(this),
        ];
    }

    public static ClassroomRuntime CreateDefault(string agentStateDirectory, Action<string>? hardenState) => new(
        new ClassroomPaths(Path.Combine(agentStateDirectory, "classroom"), Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "DMS", "ClassroomLock")),
        new MachinePolicyRegistry(), new WindowsHostsFile(), new SystemProcessCatalog(), new SessionHelperLauncher(), new WtsApi(),
        hardenState: hardenState, lockDirAcl: ClassroomAcl.AllowUsersReadOnly);

    public IReadOnlyList<IJobHandler> Handlers { get; }

    /// <summary>Starts the timer and resumes a profile that was active before a restart (reapplied, or reverted when its time has passed).</summary>
    public void Start()
    {
        lock (_gate)
        {
            ClassroomActiveState? state = LoadState();
            if (state is not null)
            {
                if (state.EndsAt <= _clock())
                {
                    RevertLocked("expired while the agent was stopped");
                }
                else
                {
                    try
                    {
                        ClassroomProfile profile = ParseStored(state);
                        // Under write protection the policy values were discarded by the restart: write them again (idempotent).
                        state.Snapshots = MergeSnapshots(state.Snapshots, _applier.Apply(profile, true, out bool h));
                        state.HostsApplied = state.HostsApplied || h;
                        SaveState(state);
                    }
                    catch (Exception)
                    {
                        // keep the state: the next tick or the revert still cleans up
                    }
                }
            }
        }

        if (_timerEnabled)
        {
            _timer ??= new Timer(_ => Tick(), null, TickInterval, TickInterval);
        }
    }

    // ---- profile ----

    public ClassroomActiveState ApplyProfile(string runId, DateTimeOffset endsAt, ClassroomProfile profile, string profileJson)
    {
        lock (_gate)
        {
            if (LoadState() is not null)
            {
                RevertLocked("replaced by a new class");
            }

            var state = new ClassroomActiveState { RunId = runId, AppliedAt = _clock(), EndsAt = endsAt, ProfileJson = profileJson };
            // Save the (empty) state first: a crash half way still leaves a state whose revert is safe.
            SaveState(state);
            state.Snapshots = _applier.Apply(profile, true, out bool hostsApplied).ToList();
            state.HostsApplied = hostsApplied;
            SaveState(state);
            EnforceOnce(state, profile);
            return state;
        }
    }

    /// <returns>The number of things that could not be put back (0 is clean).</returns>
    public int Revert(string reason)
    {
        lock (_gate)
        {
            return RevertLocked(reason);
        }
    }

    private int RevertLocked(string reason)
    {
        ClassroomActiveState? state = LoadState();
        int problems = 0;
        if (state is not null)
        {
            problems = _applier.Revert(state.Snapshots, state.HostsApplied);
        }
        else if (_applier.HasHostsBlock())
        {
            problems = _applier.Revert([], true);
        }

        try
        {
            if (File.Exists(_paths.StateFile))
            {
                File.Delete(_paths.StateFile);
            }
        }
        catch (Exception)
        {
            problems++;
        }

        _ = reason;
        return problems;
    }

    public ClassroomActiveState? Active()
    {
        lock (_gate)
        {
            return LoadState();
        }
    }

    // ---- lock ----

    public (string Method, int Sessions, string? Error) Lock(string runId, string title, string message, int minutes)
    {
        lock (_gate)
        {
            var content = new LockFileContent { RunId = runId, Title = title, Message = message, ExpiresAt = _clock().AddMinutes(Math.Clamp(minutes, 1, MaxLockMinutes)) };
            IReadOnlyList<WtsSession> sessions = SafeSessions();
            var targets = sessions.Where(s => s.CanDisplay).ToList();
            if (!_launcher.IsHelperTrusted(out string reason))
            {
                // Without the helper the strongest thing a service can do is send the session back to the sign-in screen (a real lock; the user signs in again).
                int disconnected = targets.Count(s => _wts.Disconnect(s.SessionId));
                return ("disconnect", disconnected, reason);
            }

            WriteLockFile(content);
            int shown = 0;
            foreach (WtsSession s in targets)
            {
                if (_launcher.IsRunning(s.SessionId) || _launcher.Launch(s.SessionId, _paths.LockFile))
                {
                    shown++;
                }
            }

            return ("helper", shown, null);
        }
    }

    public int Unlock()
    {
        lock (_gate)
        {
            try
            {
                if (File.Exists(_paths.LockFile))
                {
                    File.Delete(_paths.LockFile);
                }
            }
            catch (Exception)
            {
                // the helper also exits when the lock expires
            }

            int stopped = 0;
            foreach (WtsSession s in SafeSessions())
            {
                if (_launcher.IsRunning(s.SessionId))
                {
                    _launcher.Stop(s.SessionId);
                    stopped++;
                }
            }

            return stopped;
        }
    }

    public LockFileContent? CurrentLock()
    {
        try
        {
            if (!File.Exists(_paths.LockFile))
            {
                return null;
            }

            LockFileContent? c = JsonSerializer.Deserialize<LockFileContent>(File.ReadAllText(_paths.LockFile), Json);
            return c is not null && c.ExpiresAt > _clock() ? c : null;
        }
        catch (Exception)
        {
            return null;
        }
    }

    // ---- timer ----

    /// <summary>One step: revert an expired profile, enforce the kill-list, keep the lock on screen. Never throws.</summary>
    public void Tick()
    {
        try
        {
            lock (_gate)
            {
                ClassroomActiveState? state = LoadState();
                if (state is not null)
                {
                    if (state.EndsAt <= _clock())
                    {
                        RevertLocked("end time reached");
                    }
                    else
                    {
                        ClassroomProfile profile = ParseStored(state);
                        if (_clock() - _lastSweep >= TimeSpan.FromSeconds(profile.EnforceIntervalSeconds))
                        {
                            EnforceOnce(state, profile);
                        }
                    }
                }

                LockContentWatchdog();
            }
        }
        catch (Exception)
        {
            // a background tick must never take the service down
        }
    }

    private void LockContentWatchdog()
    {
        LockFileContent? lockContent = CurrentLock();
        if (lockContent is null)
        {
            if (File.Exists(_paths.LockFile))
            {
                try { File.Delete(_paths.LockFile); } catch (Exception) { /* ignore */ }
            }

            return;
        }

        if (!_launcher.IsHelperTrusted(out _))
        {
            return;
        }

        foreach (WtsSession s in SafeSessions().Where(s => s.CanDisplay))
        {
            if (!_launcher.IsRunning(s.SessionId))
            {
                _launcher.Launch(s.SessionId, _paths.LockFile); // a student closed it, or signed in after the lock was set
            }
        }
    }

    private void EnforceOnce(ClassroomActiveState state, ClassroomProfile profile)
    {
        _lastSweep = _clock();
        IReadOnlyList<string> killed = _enforcer.Sweep(profile);
        if (killed.Count > 0)
        {
            state.KilledCount += killed.Count;
            state.RecentKills.AddRange(killed);
            if (state.RecentKills.Count > 50)
            {
                state.RecentKills.RemoveRange(0, state.RecentKills.Count - 50);
            }

            SaveState(state);
        }
    }

    // ---- report ----

    public Dictionary<string, object?> BuildReport()
    {
        ClassroomActiveState? state = Active();
        LockFileContent? lockContent = CurrentLock();
        var users = new List<Dictionary<string, object?>>();
        foreach (WtsSession s in SafeSessions().Where(s => s.HasUser))
        {
            users.Add(new Dictionary<string, object?>
            {
                ["session_id"] = s.SessionId,
                ["user"] = s.UserName,
                ["domain"] = s.Domain,
                ["state"] = s.State.ToString().ToLowerInvariant(),
                ["locked"] = lockContent is not null && _launcher.IsRunning(s.SessionId),
            });
        }

        return new Dictionary<string, object?>
        {
            ["users"] = users,
            ["locked"] = lockContent is not null,
            ["lock_run_id"] = lockContent?.RunId,
            ["profile_active"] = state is not null,
            ["profile_run_id"] = state?.RunId,
            ["profile_ends_at"] = state?.EndsAt.ToString("O"),
            ["killed_count"] = state?.KilledCount ?? 0,
            ["recent_kills"] = state?.RecentKills.TakeLast(10).ToList() ?? [],
            ["helper_installed"] = _launcher.IsHelperTrusted(out _),
            ["reported_at"] = _clock().ToString("O"),
        };
    }

    // ---- helpers ----

    private static readonly JsonSerializerOptions Json = new() { PropertyNameCaseInsensitive = true, WriteIndented = false };

    private IReadOnlyList<WtsSession> SafeSessions()
    {
        try
        {
            return _wts.EnumerateSessions();
        }
        catch (Exception)
        {
            return [];
        }
    }

    private static ClassroomProfile ParseStored(ClassroomActiveState state)
    {
        using JsonDocument doc = JsonDocument.Parse(state.ProfileJson);
        return ClassroomProfileParser.Parse(doc.RootElement);
    }

    private static List<RegistrySnapshot> MergeSnapshots(List<RegistrySnapshot> original, IReadOnlyList<RegistrySnapshot> again)
    {
        // The original snapshots hold the pre-class values; a re-apply after a restart sees either those (policy discarded) or ours (policy kept). Keep the originals.
        return original.Count > 0 ? original : again.ToList();
    }

    private ClassroomActiveState? LoadState()
    {
        try
        {
            return File.Exists(_paths.StateFile) ? JsonSerializer.Deserialize<ClassroomActiveState>(File.ReadAllText(_paths.StateFile), Json) : null;
        }
        catch (Exception)
        {
            return null;
        }
    }

    private void SaveState(ClassroomActiveState state)
    {
        Directory.CreateDirectory(_paths.StateDirectory);
        _hardenState?.Invoke(_paths.StateDirectory);
        WriteAtomic(_paths.StateFile, JsonSerializer.Serialize(state, Json));
    }

    private void WriteLockFile(LockFileContent content)
    {
        Directory.CreateDirectory(_paths.LockDirectory);
        _lockDirAcl?.Invoke(_paths.LockDirectory);
        WriteAtomic(_paths.LockFile, JsonSerializer.Serialize(content, Json));
    }

    private static void WriteAtomic(string path, string text)
    {
        string tmp = path + ".tmp";
        File.WriteAllText(tmp, text);
        File.Move(tmp, path, overwrite: true);
    }

    public void Dispose() => _timer?.Dispose();
}

/// <summary>Directory ACL for the lock file: SYSTEM and Administrators full control, every other user read only (the helper runs as the signed-in user).</summary>
public static class ClassroomAcl
{
    public static void AllowUsersReadOnly(string path)
    {
        var directory = new DirectoryInfo(path);
        var security = new System.Security.AccessControl.DirectorySecurity();
        security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
        const System.Security.AccessControl.InheritanceFlags inherit = System.Security.AccessControl.InheritanceFlags.ContainerInherit | System.Security.AccessControl.InheritanceFlags.ObjectInherit;
        foreach (System.Security.Principal.WellKnownSidType sid in new[] { System.Security.Principal.WellKnownSidType.LocalSystemSid, System.Security.Principal.WellKnownSidType.BuiltinAdministratorsSid })
        {
            security.AddAccessRule(new System.Security.AccessControl.FileSystemAccessRule(new System.Security.Principal.SecurityIdentifier(sid, null),
                System.Security.AccessControl.FileSystemRights.FullControl, inherit, System.Security.AccessControl.PropagationFlags.None, System.Security.AccessControl.AccessControlType.Allow));
        }

        security.AddAccessRule(new System.Security.AccessControl.FileSystemAccessRule(new System.Security.Principal.SecurityIdentifier(System.Security.Principal.WellKnownSidType.BuiltinUsersSid, null),
            System.Security.AccessControl.FileSystemRights.ReadAndExecute, inherit, System.Security.AccessControl.PropagationFlags.None, System.Security.AccessControl.AccessControlType.Allow));
        directory.SetAccessControl(security);
    }
}

internal static class ClassroomPayload
{
    public static string Str(CommandEnvelopeDto e, string name, string fallback = "")
    {
        if (e.Payload.TryGetValue(name, out object? v) && v is not null)
        {
            return v is JsonElement je ? (je.ValueKind == JsonValueKind.String ? je.GetString() ?? fallback : fallback) : v.ToString() ?? fallback;
        }

        return fallback;
    }

    public static JsonElement Element(CommandEnvelopeDto e, string name)
    {
        if (e.Payload.TryGetValue(name, out object? v) && v is not null)
        {
            return v is JsonElement je ? je : JsonSerializer.SerializeToElement(v);
        }

        return default;
    }

    public static string Clip(string s, int max)
    {
        string t = new string(s.Where(c => !char.IsControl(c) || c is '\r' or '\n').ToArray()).Trim();
        return t.Length > max ? t[..max] : t;
    }

    public static (string, int, object?) Fail(string code, string message) => ("failed", 1, new Dictionary<string, object?> { ["error_code"] = code, ["error"] = message, ["message"] = message });
}

/// <summary><c>classroom_apply_profile</c>: payload <c>{ run_id, ends_at, profile: {...} }</c>. The profile reverts by itself at <c>ends_at</c>.</summary>
public sealed class ClassroomApplyProfileHandler(ClassroomRuntime runtime) : IJobHandler
{
    public string JobType => "classroom_apply_profile";

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        try
        {
            string runId = ClassroomPayload.Str(envelope, "run_id");
            if (runId.Length == 0 || !DateTimeOffset.TryParse(ClassroomPayload.Str(envelope, "ends_at"), out DateTimeOffset endsAt))
            {
                return Task.FromResult(ClassroomPayload.Fail("invalid_payload", "'run_id' and 'ends_at' are required."));
            }

            JsonElement profileEl = ClassroomPayload.Element(envelope, "profile");
            ClassroomProfile profile = ClassroomProfileParser.Parse(profileEl);
            ClassroomActiveState state = runtime.ApplyProfile(runId, endsAt, profile, profileEl.GetRawText());
            return Task.FromResult<(string, int, object?)>(("success", 0, new Dictionary<string, object?>
            {
                ["message"] = "The lab profile is active.",
                ["run_id"] = runId,
                ["ends_at"] = endsAt.ToString("O"),
                ["hosts_applied"] = state.HostsApplied,
                ["policies_written"] = state.Snapshots.Count,
                ["killed"] = state.KilledCount,
            }));
        }
        catch (ClassroomPayloadException ex)
        {
            return Task.FromResult(ClassroomPayload.Fail("invalid_payload", ex.Message));
        }
        catch (Exception ex)
        {
            runtime.Revert("apply failed");
            return Task.FromResult(ClassroomPayload.Fail("apply_failed", "The lab profile could not be applied and was taken off again: " + ex.Message));
        }
    }
}

/// <summary><c>classroom_revert_profile</c>: takes the active lab profile off (idempotent) and unlocks screens. Payload <c>{ run_id? }</c>.</summary>
public sealed class ClassroomRevertProfileHandler(ClassroomRuntime runtime) : IJobHandler
{
    public string JobType => "classroom_revert_profile";

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string runId = ClassroomPayload.Str(envelope, "run_id");
        ClassroomActiveState? active = runtime.Active();
        if (runId.Length > 0 && active is not null && active.RunId != runId)
        {
            // A late revert of an older class must not undo the class that is running now.
            return Task.FromResult<(string, int, object?)>(("success", 0, new Dictionary<string, object?> { ["message"] = "A different class is active; nothing was reverted.", ["reverted"] = false }));
        }

        int problems = runtime.Revert("revert job");
        runtime.Unlock();
        return Task.FromResult<(string, int, object?)>((problems == 0 ? "success" : "failed", problems == 0 ? 0 : 1, new Dictionary<string, object?>
        {
            ["message"] = problems == 0 ? "The lab profile was taken off." : $"{problems} setting(s) could not be put back.",
            ["reverted"] = problems == 0,
            ["problems"] = problems,
        }));
    }
}

/// <summary><c>classroom_lock</c>: full-screen lock in the signed-in user's session. Payload <c>{ run_id, title?, message, minutes }</c>.</summary>
public sealed class ClassroomLockHandler(ClassroomRuntime runtime) : IJobHandler
{
    public string JobType => "classroom_lock";

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string message = ClassroomPayload.Clip(ClassroomPayload.Str(envelope, "message", "Please look at the front of the room."), 500);
        string title = ClassroomPayload.Clip(ClassroomPayload.Str(envelope, "title", "This computer is locked"), 80);
        int minutes = 60;
        if (envelope.Payload.TryGetValue("minutes", out object? mv) && mv is JsonElement je && je.ValueKind == JsonValueKind.Number && je.TryGetInt32(out int m))
        {
            minutes = Math.Clamp(m, 1, ClassroomRuntime.MaxLockMinutes);
        }

        (string method, int sessions, string? error) = runtime.Lock(ClassroomPayload.Str(envelope, "run_id"), title, message, minutes);
        return Task.FromResult<(string, int, object?)>(("success", 0, new Dictionary<string, object?>
        {
            ["message"] = sessions == 0 ? "Nobody is signed in on this PC; there was nothing to lock." : $"The screen was locked ({method}).",
            ["method"] = method,
            ["sessions"] = sessions,
            ["warning"] = error,
        }));
    }
}

/// <summary><c>classroom_unlock</c>: removes the lock screen.</summary>
public sealed class ClassroomUnlockHandler(ClassroomRuntime runtime) : IJobHandler
{
    public string JobType => "classroom_unlock";

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        int stopped = runtime.Unlock();
        return Task.FromResult<(string, int, object?)>(("success", 0, new Dictionary<string, object?> { ["message"] = "The lock was removed.", ["sessions"] = stopped }));
    }
}

/// <summary><c>classroom_report</c>: who is signed in, lock state, profile state. Read only; shows no screen content and no keystrokes.</summary>
public sealed class ClassroomReportHandler(ClassroomRuntime runtime) : IJobHandler
{
    public string JobType => "classroom_report";

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
        => Task.FromResult<(string, int, object?)>(("success", 0, runtime.BuildReport()));
}
