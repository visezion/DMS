using System.Text.Json;
using System.Text.Json.Serialization;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Protection.Maintenance;

/// <summary>Phase names of the maintenance workflow (contract section 2 and 4.1).</summary>
public static class MaintenancePhases
{
    public const string Preflight = "preflight";
    public const string ThawRequested = "thaw_requested";
    public const string ThawedVerified = "thawed_verified";
    public const string Executing = "executing";
    public const string RefreezeRequested = "refreeze_requested";
    public const string Verifying = "verifying";
    public const string Completed = "completed";
    public const string Failed = "failed";
    public const string Cancelled = "cancelled";
    public const string TimedOut = "timed_out";

    public static bool IsTerminal(string phase) => phase is Completed or Failed or Cancelled or TimedOut;
}

/// <summary>Status values of a task in the persisted state.</summary>
public static class MaintenanceTaskStatus
{
    public const string Pending = "pending";
    public const string Running = "running";
    public const string Succeeded = "succeeded";
    public const string Failed = "failed";
    public const string Skipped = "skipped";
}

/// <summary>One task of a maintenance run and what became of it. The task's payload is not stored here: it is read from the signed command.</summary>
public sealed class MaintenanceTaskState
{
    [JsonPropertyName("index")] public int Index { get; set; }

    [JsonPropertyName("job_type")] public string JobType { get; set; } = string.Empty;

    [JsonPropertyName("continue_on_error")] public bool ContinueOnError { get; set; }

    [JsonPropertyName("status")] public string Status { get; set; } = MaintenanceTaskStatus.Pending;

    [JsonPropertyName("exit_code")] public int? ExitCode { get; set; }

    [JsonPropertyName("started_at")] public DateTimeOffset? StartedAt { get; set; }

    [JsonPropertyName("finished_at")] public DateTimeOffset? FinishedAt { get; set; }

    [JsonPropertyName("error")] public string? Error { get; set; }

    /// <summary>Short excerpts of the handler result (output, error text); bounded, never a report or a secret.</summary>
    [JsonPropertyName("output")] public Dictionary<string, string>? Output { get; set; }
}

/// <summary>One line of the per-phase log that ends up in the job result.</summary>
public sealed class MaintenanceLogEntry
{
    [JsonPropertyName("at")] public DateTimeOffset At { get; set; }

    [JsonPropertyName("phase")] public string Phase { get; set; } = string.Empty;

    [JsonPropertyName("message")] public string Message { get; set; } = string.Empty;
}

/// <summary>
/// The orchestrator's persisted state: what it needs to continue a maintenance run after the agent or the whole device restarted.
/// It lives in the agent state directory (the one the engine's <c>dms_agent_state</c> preset excludes from the write filter), is written
/// atomically, and holds <b>no secrets</b>: no protection report and no recovery key. Everything that is executed (the task list) is
/// read back from <see cref="SignedCommand"/> and its signature is verified again before any task runs.
/// </summary>
public sealed class MaintenanceState
{
    public const string SchemaId = "dms.agent.maintenance-state.v1";

    [JsonPropertyName("schema")] public string Schema { get; set; } = SchemaId;

    [JsonPropertyName("maintenance_id")] public string MaintenanceId { get; set; } = string.Empty;

    /// <summary>The job run id the result is posted to.</summary>
    [JsonPropertyName("command_id")] public string CommandId { get; set; } = string.Empty;

    /// <summary>The server's <c>protection_commands</c> id (prefix of the engine idempotency keys).</summary>
    [JsonPropertyName("server_command_id")] public string? ServerCommandId { get; set; }

    /// <summary>The signed command exactly as received (envelope and signature).</summary>
    [JsonPropertyName("signed_command")] public JsonElement SignedCommand { get; set; }

    [JsonPropertyName("phase")] public string Phase { get; set; } = MaintenancePhases.Preflight;

    /// <summary>The outcome once decided (<c>completed</c>, <c>failed</c>, <c>cancelled</c>, <c>timed_out</c>); the result is posted next.</summary>
    [JsonPropertyName("final_outcome")] public string? FinalOutcome { get; set; }

    /// <summary>The outcome the tasks produced, applied once the device has been returned to its prior mode.</summary>
    [JsonPropertyName("pending_outcome")] public string? PendingOutcome { get; set; }

    [JsonPropertyName("error_code")] public string? ErrorCode { get; set; }

    [JsonPropertyName("error_message")] public string? ErrorMessage { get; set; }

    [JsonPropertyName("duration_minutes")] public int DurationMinutes { get; set; }

    [JsonPropertyName("restart_delay_seconds")] public int RestartDelaySeconds { get; set; }

    [JsonPropertyName("lock_users")] public bool LockUsers { get; set; }

    [JsonPropertyName("require_no_users")] public bool RequireNoUsers { get; set; }

    [JsonPropertyName("notify_message")] public string? NotifyMessage { get; set; }

    [JsonPropertyName("created_at")] public DateTimeOffset CreatedAt { get; set; }

    [JsonPropertyName("started_at")] public DateTimeOffset? StartedAt { get; set; }

    [JsonPropertyName("deadline_at")] public DateTimeOffset? DeadlineAt { get; set; }

    /// <summary>The device was already thawed when the window opened: no restarts, the prior mode is restored at the end.</summary>
    [JsonPropertyName("already_thawed")] public bool AlreadyThawed { get; set; }

    /// <summary>What the preflight report said about the current session (used only if the agent was interrupted while the window was opening).</summary>
    [JsonPropertyName("pre_session_thawed")] public bool PreSessionThawed { get; set; }

    /// <summary>The requested mode before the window opened (wire name). The engine restores it at the end.</summary>
    [JsonPropertyName("prior_mode")] public string? PriorMode { get; set; }

    [JsonPropertyName("engine_ended")] public bool EngineEnded { get; set; }

    [JsonPropertyName("end_requested_at")] public DateTimeOffset? EndRequestedAt { get; set; }

    [JsonPropertyName("restart_scheduled")] public bool RestartScheduled { get; set; }

    [JsonPropertyName("restart_problem")] public string? RestartProblem { get; set; }

    [JsonPropertyName("restarts_scheduled")] public int RestartsScheduled { get; set; }

    [JsonPropertyName("cancel_requested")] public bool CancelRequested { get; set; }

    [JsonPropertyName("result_posted")] public bool ResultPosted { get; set; }

    /// <summary>The server refused the final result for good (or never took it): it was dropped so that it does not block later runs.</summary>
    [JsonPropertyName("result_undeliverable")] public bool ResultUndeliverable { get; set; }

    /// <summary>Opening the window was not confirmed by the engine (a timeout or a lost connection): the workflow checks with the engine before it believes "no window".</summary>
    [JsonPropertyName("start_ambiguous")] public bool StartAmbiguous { get; set; }

    [JsonPropertyName("finished_at")] public DateTimeOffset? FinishedAt { get; set; }

    [JsonPropertyName("tasks")] public List<MaintenanceTaskState> Tasks { get; set; } = [];

    [JsonPropertyName("log")] public List<MaintenanceLogEntry> Log { get; set; } = [];

    [JsonPropertyName("updated_at")] public DateTimeOffset UpdatedAt { get; set; }

    public SignedCommandDto GetSignedCommand() =>
        JsonSerializer.Deserialize<SignedCommandDto>(SignedCommand.GetRawText())
        ?? throw new InvalidOperationException("The persisted command is empty.");

    public void AddLog(DateTimeOffset now, string phase, string message)
    {
        Log.Add(new MaintenanceLogEntry { At = now, Phase = phase, Message = message });
        if (Log.Count > 200)
        {
            Log.RemoveRange(0, Log.Count - 200);
        }
    }
}

/// <summary>The validated <c>protection_maintenance</c> payload (contract 4.1).</summary>
public sealed record MaintenanceRequest(
    string MaintenanceId,
    int DurationMinutes,
    bool LockUsers,
    bool RequireNoUsers,
    int RestartDelaySeconds,
    string? NotifyTitle,
    string? NotifyMessage,
    string? ServerCommandId,
    IReadOnlyList<MaintenanceTaskSpec> Tasks)
{
    public const int MaxTasks = 50;

    /// <summary>Validates the payload. Only the allowed task job types may appear; anything else is <c>invalid_request</c>.</summary>
    public static MaintenanceRequest Parse(PayloadReader payload)
    {
        string id = payload.RequireString("maintenance_id");
        if (!Guid.TryParse(id, out _))
        {
            throw new PayloadException("'maintenance_id' must be a uuid.");
        }

        int duration = payload.GetInt("duration_minutes") ?? throw new PayloadException("'duration_minutes' is required.");
        if (duration is < 1 or > 1440)
        {
            throw new PayloadException("'duration_minutes' must be between 1 and 1440.");
        }

        int delay = payload.GetInt("restart_delay_seconds") ?? 120;
        if (delay is < 0 or > 3600)
        {
            throw new PayloadException("'restart_delay_seconds' must be between 0 and 3600.");
        }

        delay = Math.Max(delay, RestartPolicy.MinDelaySeconds);

        string? onFailure = payload.GetString("on_failure");
        if (onFailure is not null && !string.Equals(onFailure, "refreeze", StringComparison.Ordinal))
        {
            throw new PayloadException("'on_failure' must be refreeze.");
        }

        PayloadReader? notify = payload.GetObject("notify");
        var tasks = new List<MaintenanceTaskSpec>();
        IReadOnlyList<PayloadReader> taskItems = payload.GetObjectArray("tasks");
        if (taskItems.Count > MaxTasks)
        {
            throw new PayloadException($"'tasks' may contain at most {MaxTasks} tasks.");
        }

        for (int i = 0; i < taskItems.Count; i++)
        {
            string jobType = taskItems[i].RequireString("job_type");
            if (!ProtectionJobTypes.MaintenanceTaskTypes.Contains(jobType))
            {
                throw new PayloadException($"Task {i + 1}: the job type '{jobType}' is not allowed in a maintenance window.");
            }

            if (taskItems[i].GetObject("payload") is null)
            {
                throw new PayloadException($"Task {i + 1}: 'payload' must be an object.");
            }

            tasks.Add(new MaintenanceTaskSpec(i, jobType, taskItems[i].GetBool("continue_on_error") ?? false));
        }

        return new MaintenanceRequest(
            id,
            duration,
            payload.GetBool("lock_users") ?? false,
            payload.GetBool("require_no_users") ?? false,
            delay,
            notify?.GetString("title"),
            notify?.GetString("message"),
            payload.GetString("command_id"),
            tasks);
    }
}

/// <summary>One task of a request.</summary>
public sealed record MaintenanceTaskSpec(int Index, string JobType, bool ContinueOnError);

/// <summary>Persists <see cref="MaintenanceState"/> atomically (temp file, flush, replace).</summary>
public sealed class MaintenanceStateStore
{
    /// <summary>How many times a state file that is busy at the moment is read before the failure is passed on (the waits add up to 0.4 s).</summary>
    public const int LoadAttempts = 5;

    private static readonly JsonSerializerOptions Options = new() { WriteIndented = false };
    private readonly string _directory;
    private readonly Action<string>? _hardenDirectory;
    private readonly Func<DirectoryInfo, bool>? _allowedLink;
    private readonly object _gate = new();
    private bool _hardened;

    /// <param name="allowedLink">Accepts the agent state directory when the protection engine made it a junction (<see cref="TrustedStateLink.Allows"/>); <c>null</c> = no link at all.</param>
    public MaintenanceStateStore(string directory, Action<string>? hardenDirectory = null, Func<DirectoryInfo, bool>? allowedLink = null)
    {
        _directory = directory;
        _hardenDirectory = hardenDirectory;
        _allowedLink = allowedLink;
    }

    public string DirectoryPath => _directory;

    public string FilePath => Path.Combine(_directory, "active.json");

    /// <summary>True when a state file exists (cheap check for the Worker loop).</summary>
    public bool Exists => File.Exists(FilePath);

    /// <summary>
    /// The persisted state, or <c>null</c> when there is none. A file that is not valid JSON is set aside and treated as no state; a file that
    /// cannot be read at the moment (a virus scanner or an indexer has it open) is tried again and, if it stays unreadable, the
    /// <see cref="IOException"/> reaches the caller: a busy file is not a damaged one.
    /// </summary>
    public MaintenanceState? Load()
    {
        lock (_gate)
        {
            for (int attempt = 1; ; attempt++)
            {
                if (!File.Exists(FilePath))
                {
                    return null;
                }

                try
                {
                    return JsonSerializer.Deserialize<MaintenanceState>(File.ReadAllText(FilePath), Options);
                }
                catch (JsonException)
                {
                    try
                    {
                        File.Move(FilePath, Path.Combine(_directory, $"active.damaged-{DateTime.UtcNow:yyyyMMddHHmmss}.json"), overwrite: true);
                    }
                    catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
                    {
                        // Leave it; the next load fails the same way.
                    }

                    return null;
                }
                catch (IOException) when (attempt < LoadAttempts)
                {
                    Thread.Sleep(40 * attempt);
                }
            }
        }
    }

    public void Save(MaintenanceState state)
    {
        lock (_gate)
        {
            SafeFolder.EnsureNoLinks(_directory, levels: 4, _allowedLink); // ...\DMS\Agent\state\maintenance: none of the four may be a link, except state when the engine made it one
            if (!_hardened)
            {
                try
                {
                    _hardenDirectory?.Invoke(_directory);
                    _hardened = true;
                }
                catch (Exception)
                {
                    // Best effort, and tried again with the next save: the signed command is verified before anything runs, so a readable file is
                    // not a way in by itself.
                }
            }

            string temp = Path.Combine(_directory, $"active.{Guid.NewGuid():N}.tmp");
            try
            {
                using (var stream = new FileStream(temp, FileMode.CreateNew, FileAccess.Write, FileShare.None))
                {
                    JsonSerializer.Serialize(stream, state, Options);
                    stream.Flush(flushToDisk: true);
                }

                SafeFile.ReplaceWithRetry(temp, FilePath);
            }
            finally
            {
                SafeFile.TryDelete(temp); // what is left of a failed write; never allowed to hide the reason it failed
            }
        }
    }

    /// <summary>Removes the state (a run that never started).</summary>
    public void Delete()
    {
        lock (_gate)
        {
            SafeFile.DeleteWithRetry(FilePath);
        }
    }
}
