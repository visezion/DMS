using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;
using System.Text.Json.Serialization;

namespace Dms.Agent.Core.Protection;

/// <summary>One command the agent has started or finished, as the journal remembers it.</summary>
public sealed class JournalEntry
{
    public const string Running = "running";
    public const string Succeeded = "succeeded";

    [JsonPropertyName("job_type")] public string JobType { get; set; } = string.Empty;

    [JsonPropertyName("command_id")] public string CommandId { get; set; } = string.Empty;

    /// <summary><c>running</c> (started, no outcome recorded: an interrupted run) or <c>succeeded</c>.</summary>
    [JsonPropertyName("state")] public string State { get; set; } = Running;

    [JsonPropertyName("status")] public string Status { get; set; } = string.Empty;

    [JsonPropertyName("exit_code")] public int ExitCode { get; set; }

    [JsonPropertyName("started_at")] public DateTimeOffset StartedAt { get; set; }

    [JsonPropertyName("recorded_at")] public DateTimeOffset RecordedAt { get; set; }

    /// <summary>The handler result without the protection report (a fresh one is attached on a replay). <c>null</c> while the command is running.</summary>
    [JsonPropertyName("result")] public JsonElement? Result { get; set; }
}

/// <summary>
/// Durable idempotency by <c>command_id</c> for the protection jobs whose effects live in the agent itself (power actions, user
/// notifications, Wake-on-LAN, engine install and uninstall). Contract section 4: "a repeated <c>command_id</c> is treated as already
/// applied and returns the original outcome", also after an agent restart (F-11: the envelope replay set is memory-only; test X-03).
/// Engine operations (mode, configuration, local password, the maintenance window) are idempotent in the engine itself, which
/// remembers their <c>command_id</c> durably, so they do not use this journal.
/// <list type="bullet">
/// <item>A record is written <b>before</b> the effect (<c>running</c>) and completed afterwards (<c>succeeded</c> with the result). A repeat
/// of a succeeded command returns that result without doing anything; a repeat of a command that is still <c>running</c> (the agent
/// was stopped in the middle) is refused, because whether the effect happened is unknown and repeating a restart or an install blindly is worse
/// than asking the operator for a new command.</item>
/// <item>A failed command is forgotten, so that it can be retried.</item>
/// <item>The file lives in the agent state directory that the engine's <c>dms_agent_state</c> preset keeps across restarts, is bounded
/// (entries, age and result size) and holds no secrets: the protection report is never stored, and the result passes the secret redactor.</item>
/// </list>
/// </summary>
public sealed class ProtectionCommandJournal
{
    public const int MaxEntries = 200;
    public const int MaxResultBytes = 64 * 1024;

    /// <summary>How many times a journal file that is busy at the moment is read before the failure is passed on (the waits add up to 0.4 s).</summary>
    public const int LoadAttempts = 5;
    public static readonly TimeSpan Retention = TimeSpan.FromDays(2);

    private static readonly JsonSerializerOptions Options = new() { WriteIndented = false };
    private readonly string _directory;
    private readonly Func<DateTimeOffset> _clock;
    private readonly Action<string>? _hardenDirectory;
    private readonly Func<DirectoryInfo, bool>? _allowedLink;
    private readonly object _gate = new();
    private bool _hardened;

    /// <param name="allowedLink">Accepts the agent state directory when the protection engine made it a junction (<see cref="TrustedStateLink.Allows"/>); <c>null</c> = no link at all.</param>
    public ProtectionCommandJournal(string directory, Func<DateTimeOffset>? clock = null, Action<string>? hardenDirectory = null, Func<DirectoryInfo, bool>? allowedLink = null)
    {
        _directory = directory;
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        _hardenDirectory = hardenDirectory;
        _allowedLink = allowedLink;
    }

    public string FilePath => Path.Combine(_directory, "journal.json");

    /// <summary>The entry for this command, or <c>null</c> when the agent has never seen it (or the record has expired).</summary>
    public JournalEntry? Find(string jobType, string commandId)
    {
        lock (_gate)
        {
            return Load().FirstOrDefault(e => Matches(e, jobType, commandId));
        }
    }

    /// <summary>Records that the command is about to run. Written before the effect.</summary>
    public void Begin(string jobType, string commandId)
    {
        lock (_gate)
        {
            List<JournalEntry> entries = Load();
            entries.RemoveAll(e => Matches(e, jobType, commandId));
            DateTimeOffset now = _clock();
            entries.Add(new JournalEntry { JobType = jobType, CommandId = commandId, State = JournalEntry.Running, StartedAt = now, RecordedAt = now });
            Save(entries);
        }
    }

    /// <summary>Records the successful outcome. <paramref name="result"/> is stored without its <c>protection</c> report and with secrets masked.</summary>
    public void Complete(string jobType, string commandId, string status, int exitCode, object? result)
    {
        lock (_gate)
        {
            List<JournalEntry> entries = Load();
            JournalEntry entry = entries.FirstOrDefault(e => Matches(e, jobType, commandId))
                ?? new JournalEntry { JobType = jobType, CommandId = commandId, StartedAt = _clock() };
            if (!entries.Contains(entry))
            {
                entries.Add(entry);
            }

            entry.State = JournalEntry.Succeeded;
            entry.Status = status;
            entry.ExitCode = exitCode;
            entry.RecordedAt = _clock();
            entry.Result = SafeResult(result);
            Save(entries);
        }
    }

    /// <summary>Removes the record (the command failed, so a retry may run it again).</summary>
    public void Forget(string jobType, string commandId)
    {
        lock (_gate)
        {
            List<JournalEntry> entries = Load();
            if (entries.RemoveAll(e => Matches(e, jobType, commandId)) > 0)
            {
                Save(entries);
            }
        }
    }

    private static bool Matches(JournalEntry entry, string jobType, string commandId) =>
        string.Equals(entry.JobType, jobType, StringComparison.OrdinalIgnoreCase)
        && string.Equals(entry.CommandId, commandId, StringComparison.OrdinalIgnoreCase);

    /// <summary>The result as JSON: no <c>protection</c> report, secrets masked, bounded in size.</summary>
    internal static JsonElement SafeResult(object? result)
    {
        var kept = new JsonObject();
        try
        {
            JsonElement element = JsonSerializer.SerializeToElement(result);
            if (element.ValueKind == JsonValueKind.Object)
            {
                foreach (JsonProperty property in element.EnumerateObject())
                {
                    if (property.NameEquals("protection"))
                    {
                        continue;
                    }

                    kept[property.Name] = property.NameEquals("targets") && property.Value.ValueKind == JsonValueKind.Array
                        ? CompactTargets(property.Value)
                        : Redact(property.Value, property.Name);
                }
            }
        }
        catch (Exception ex) when (ex is NotSupportedException or JsonException or InvalidOperationException)
        {
            kept = new JsonObject();
        }

        string text = kept.ToJsonString();
        if (Encoding.UTF8.GetByteCount(text) > MaxResultBytes)
        {
            var reduced = new JsonObject { ["truncated"] = true };
            foreach (string key in new[] { "message", "error_code", "action", "version" })
            {
                if (kept[key] is JsonValue value && value.TryGetValue(out string? s) && s is not null)
                {
                    reduced[key] = s.Length <= 500 ? s : s[..500];
                }
            }

            text = reduced.ToJsonString();
        }

        using JsonDocument document = JsonDocument.Parse(text);
        return document.RootElement.Clone();
    }

    /// <summary>
    /// The per-target rows of a Wake-on-LAN result reduced to what the server maps back to its commands (<c>device_id</c>, <c>status</c>,
    /// <c>error_code</c>), so that a result with many targets is stored whole rather than cut down to a few fields.
    /// </summary>
    private static JsonArray CompactTargets(JsonElement targets)
    {
        var rows = new JsonArray();
        foreach (JsonElement target in targets.EnumerateArray())
        {
            var row = new JsonObject();
            if (target.ValueKind == JsonValueKind.Object)
            {
                foreach (string key in new[] { "device_id", "status", "error_code" })
                {
                    if (target.TryGetProperty(key, out JsonElement value) && value.ValueKind == JsonValueKind.String)
                    {
                        row[key] = JsonValue.Create(ProtectionLogRedactor.Sanitize(value.GetString()));
                    }
                }
            }

            rows.Add(row);
        }

        return rows;
    }

    /// <summary>A copy of the value in which the value of every secret field is masked and secret-looking text inside strings is masked too.</summary>
    private static JsonNode? Redact(JsonElement element, string? propertyName = null)
    {
        if (ProtectionLogRedactor.IsSecretField(propertyName))
        {
            return JsonValue.Create(ProtectionLogRedactor.Mask);
        }

        switch (element.ValueKind)
        {
            case JsonValueKind.Object:
                var obj = new JsonObject();
                foreach (JsonProperty property in element.EnumerateObject())
                {
                    obj[property.Name] = Redact(property.Value, property.Name);
                }

                return obj;
            case JsonValueKind.Array:
                var array = new JsonArray();
                foreach (JsonElement item in element.EnumerateArray())
                {
                    array.Add(Redact(item));
                }

                return array;
            case JsonValueKind.String:
                return JsonValue.Create(ProtectionLogRedactor.Sanitize(element.GetString()));
            default:
                return JsonNode.Parse(element.GetRawText());
        }
    }

    private List<JournalEntry> Load()
    {
        for (int attempt = 1; ; attempt++)
        {
            if (!File.Exists(FilePath))
            {
                return [];
            }

            try
            {
                JournalFile? file = JsonSerializer.Deserialize<JournalFile>(File.ReadAllText(FilePath), Options);
                DateTimeOffset cutoff = _clock() - Retention;
                return (file?.Entries ?? []).Where(e => e.RecordedAt >= cutoff || e.StartedAt >= cutoff).ToList();
            }
            catch (JsonException)
            {
                // Not valid JSON: set aside and treated as empty. (A file that is merely busy is not damaged: it is tried again, and a file that
                // stays unreadable surfaces as an IOException, so that a command is not run again just because its record could not be read.)
                try
                {
                    File.Move(FilePath, Path.Combine(_directory, $"journal.damaged-{DateTime.UtcNow:yyyyMMddHHmmss}.json"), overwrite: true);
                }
                catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
                {
                    // Leave it; the next load fails the same way and the journal is treated as empty.
                }

                return [];
            }
            catch (IOException) when (attempt < LoadAttempts)
            {
                Thread.Sleep(40 * attempt);
            }
        }
    }

    private void Save(List<JournalEntry> entries)
    {
        SafeFolder.EnsureNoLinks(_directory, levels: 4, _allowedLink); // ...\DMS\Agent\state\commands: none of the four may be a link, except state when the engine made it one
        if (!_hardened)
        {
            try
            {
                _hardenDirectory?.Invoke(_directory);
                _hardened = true;
            }
            catch (Exception)
            {
                // Best effort, and tried again with the next save: the journal only suppresses repeats, it never causes anything to run.
            }
        }

        List<JournalEntry> kept = entries.OrderByDescending(e => e.RecordedAt).Take(MaxEntries).ToList();
        string temp = Path.Combine(_directory, $"journal.{Guid.NewGuid():N}.tmp");
        try
        {
            using (var stream = new FileStream(temp, FileMode.CreateNew, FileAccess.Write, FileShare.None))
            {
                JsonSerializer.Serialize(stream, new JournalFile { Entries = kept }, Options);
                stream.Flush(flushToDisk: true);
            }

            SafeFile.ReplaceWithRetry(temp, FilePath);
        }
        finally
        {
            SafeFile.TryDelete(temp); // what is left of a failed write; never allowed to hide the reason it failed
        }
    }

    private sealed class JournalFile
    {
        [JsonPropertyName("schema")] public string Schema { get; set; } = "dms.agent.command-journal.v1";

        [JsonPropertyName("entries")] public List<JournalEntry> Entries { get; set; } = [];
    }
}
