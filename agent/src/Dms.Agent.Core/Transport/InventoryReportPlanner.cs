using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;

namespace Dms.Agent.Core.Transport;

/// <summary>How a check-in carries the inventory.</summary>
public enum InventoryMode
{
    /// <summary>The whole inventory (what every check-in used to carry; still the behaviour for servers that did not announce delta support).</summary>
    Full,

    /// <summary>Only the sections whose hash changed since the last one the server received, plus the hashes of all sections.</summary>
    Delta,

    /// <summary>Nothing was collected this time: the check-in is a light heartbeat that carries the hashes of the last inventory.</summary>
    Unchanged,
}

public sealed class InventoryPlan
{
    public required InventoryMode Mode { get; init; }

    /// <summary>Whether the (slow) collectors have to run for this check-in.</summary>
    public required bool Collect { get; init; }
}

public sealed class InventoryReport
{
    public required InventoryMode Mode { get; init; }

    /// <summary>The sections to send (everything for <see cref="InventoryMode.Full"/>, the changed ones for delta, <c>null</c> for unchanged).</summary>
    public Dictionary<string, object?>? Sections { get; init; }

    /// <summary>SHA-256 per section of the last collected inventory (volatile sections excluded). <c>null</c> in legacy full mode.</summary>
    public Dictionary<string, string>? Hashes { get; init; }

    internal Dictionary<string, string>? CommitHashes { get; init; }

    internal bool CommitFull { get; init; }

    internal bool CommitCollected { get; init; }
}

/// <summary>
/// Decides how much inventory a check-in carries. Server-configurable (check-in <c>bootstrap</c> or signed policy): a full inventory every
/// <c>FullInterval</c> (default 6 h), a collect-and-compare every <c>CollectInterval</c> (default 5 min) that sends only the changed
/// sections, and nothing in between. Volatile sections (running processes, memory) only travel in the full inventory because they change on every sample.
/// Delta mode is used only when the server announced support (<c>bootstrap.inventory_delta_supported</c>): a server that stores whatever
/// arrives as "the" inventory would otherwise lose the sections that are missing from a delta.
/// </summary>
public sealed class InventoryReportPlanner
{
    public static readonly TimeSpan DefaultFullInterval = TimeSpan.FromHours(6);
    public static readonly TimeSpan DefaultCollectInterval = TimeSpan.FromMinutes(5);
    /// <summary>
    /// Sections that are live samples (they differ at every collection) and therefore only travel with the full inventory. The extended Windows
    /// telemetry is compared one level down (<c>windows_telemetry.&lt;part&gt;</c>) because its parts change at very different speeds.
    /// </summary>
    internal static readonly string[] VolatileSections =
    [
        "running_processes",
        "memory",
        "windows_telemetry.system_health_and_performance",
        "windows_telemetry.windows_event_logs",
        "windows_telemetry.process_and_application_activity",
        "windows_telemetry.authentication_and_user_activity",
        "windows_telemetry.file_and_storage_activity",
        "windows_telemetry.network_telemetry",
    ];

    private static readonly HashSet<string> VolatileKeys = new(StringComparer.OrdinalIgnoreCase)
    {
        "collected_at", "captured_at", "generated_at", "timestamp", "collected_at_utc", "captured_at_utc",
    };

    private readonly Func<DateTimeOffset> _clock;
    private DateTimeOffset _lastFullSent = DateTimeOffset.MinValue;
    private DateTimeOffset _lastCollected = DateTimeOffset.MinValue;
    private Dictionary<string, string> _acknowledgedHashes = new(StringComparer.Ordinal);
    private Dictionary<string, string> _lastHashes = new(StringComparer.Ordinal);

    public InventoryReportPlanner(Func<DateTimeOffset>? clock = null)
    {
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
    }

    /// <summary>Forgets what the server has (a re-enrolment, or the server asked for a full inventory).</summary>
    public void Reset()
    {
        _lastFullSent = DateTimeOffset.MinValue;
        _lastCollected = DateTimeOffset.MinValue;
        _acknowledgedHashes = new Dictionary<string, string>(StringComparer.Ordinal);
        _lastHashes = new Dictionary<string, string>(StringComparer.Ordinal);
    }

    public InventoryPlan Plan(bool serverSupportsDelta, TimeSpan fullInterval, TimeSpan collectInterval, bool forceFull = false)
    {
        DateTimeOffset now = _clock();
        // Without acknowledged section hashes (the server only ever got legacy full inventories) a full inventory with hashes comes first.
        if (!serverSupportsDelta || forceFull || _lastFullSent == DateTimeOffset.MinValue || _acknowledgedHashes.Count == 0 || now - _lastFullSent >= fullInterval)
        {
            return new InventoryPlan { Mode = InventoryMode.Full, Collect = true };
        }

        return now - _lastCollected >= collectInterval
            ? new InventoryPlan { Mode = InventoryMode.Delta, Collect = true }
            : new InventoryPlan { Mode = InventoryMode.Unchanged, Collect = false };
    }

    /// <param name="collected">The collected inventory (<c>null</c> when the plan said not to collect).</param>
    /// <param name="serverSupportsDelta">When false, the legacy payload is produced: the whole inventory and no extra fields.</param>
    public InventoryReport Build(InventoryPlan plan, Dictionary<string, object?>? collected, bool serverSupportsDelta)
    {
        if (!serverSupportsDelta)
        {
            return new InventoryReport { Mode = InventoryMode.Full, Sections = collected ?? [], CommitFull = true, CommitCollected = true };
        }

        if (plan.Mode == InventoryMode.Unchanged || collected is null)
        {
            return new InventoryReport { Mode = InventoryMode.Unchanged, Hashes = new Dictionary<string, string>(_lastHashes, StringComparer.Ordinal) };
        }

        Dictionary<string, object?> flat = Flatten(collected);
        Dictionary<string, string> hashes = ComputeHashes(flat);
        if (plan.Mode == InventoryMode.Full)
        {
            return new InventoryReport
            {
                Mode = InventoryMode.Full,
                Sections = collected,
                Hashes = hashes,
                CommitHashes = hashes,
                CommitFull = true,
                CommitCollected = true,
            };
        }

        var changed = new Dictionary<string, object?>(StringComparer.Ordinal);
        foreach ((string section, string hash) in hashes)
        {
            if (!_acknowledgedHashes.TryGetValue(section, out string? known) || !string.Equals(known, hash, StringComparison.Ordinal))
            {
                Assign(changed, section, flat[section]);
            }
        }

        return new InventoryReport
        {
            Mode = InventoryMode.Delta,
            Sections = changed,
            Hashes = hashes,
            CommitHashes = hashes,
            CommitCollected = true,
        };
    }

    /// <summary>Call after the server accepted the check-in: only then does the report count as received.</summary>
    public void Commit(InventoryReport report)
    {
        DateTimeOffset now = _clock();
        if (report.CommitHashes is not null)
        {
            _acknowledgedHashes = new Dictionary<string, string>(report.CommitHashes, StringComparer.Ordinal);
            _lastHashes = new Dictionary<string, string>(report.CommitHashes, StringComparer.Ordinal);
        }

        if (report.CommitCollected)
        {
            _lastCollected = now;
        }

        if (report.CommitFull)
        {
            _lastFullSent = now;
        }
    }

    /// <summary>Top-level sections, except that <c>windows_telemetry</c> is split into its parts (<c>windows_telemetry.part</c>).</summary>
    internal static Dictionary<string, object?> Flatten(Dictionary<string, object?> inventory)
    {
        var flat = new Dictionary<string, object?>(StringComparer.Ordinal);
        foreach ((string section, object? value) in inventory)
        {
            if (section == "windows_telemetry" && value is IDictionary<string, object?> parts)
            {
                foreach ((string part, object? partValue) in parts)
                {
                    flat[$"windows_telemetry.{part}"] = partValue;
                }
            }
            else
            {
                flat[section] = value;
            }
        }

        return flat;
    }

    private static void Assign(Dictionary<string, object?> target, string section, object? value)
    {
        int dot = section.IndexOf('.');
        if (dot < 0)
        {
            target[section] = value;
            return;
        }

        string parent = section[..dot];
        if (!target.TryGetValue(parent, out object? existing) || existing is not Dictionary<string, object?> nested)
        {
            nested = new Dictionary<string, object?>(StringComparer.Ordinal);
            target[parent] = nested;
        }

        nested[section[(dot + 1)..]] = value;
    }

    internal static Dictionary<string, string> ComputeHashes(Dictionary<string, object?> inventory)
    {
        var hashes = new Dictionary<string, string>(StringComparer.Ordinal);
        foreach ((string section, object? value) in inventory)
        {
            string lastSegment = section[(section.LastIndexOf('.') + 1)..];
            if (VolatileKeys.Contains(section) || VolatileKeys.Contains(lastSegment) || VolatileSections.Contains(section, StringComparer.Ordinal))
            {
                continue;
            }

            JsonNode? node = JsonSerializer.SerializeToNode(value);
            string canonical = Canonicalize(node);
            hashes[section] = Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(canonical))).ToLowerInvariant();
        }

        return hashes;
    }

    private static string Canonicalize(JsonNode? node)
    {
        switch (node)
        {
            case JsonObject obj:
                return "{" + string.Join(",", obj
                    .Where(p => !VolatileKeys.Contains(p.Key))
                    .OrderBy(p => p.Key, StringComparer.Ordinal)
                    .Select(p => JsonSerializer.Serialize(p.Key) + ":" + Canonicalize(p.Value))) + "}";
            case JsonArray array:
                return "[" + string.Join(",", array.Select(Canonicalize)) + "]";
            case null:
                return "null";
            default:
                return node.ToJsonString();
        }
    }
}
