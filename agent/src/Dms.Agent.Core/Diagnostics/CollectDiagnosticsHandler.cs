using Dms.Agent.Core.Jobs;
using System.Text.Json;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Diagnostics;

/// <summary>What was asked: the sections and how far back the event logs are read.</summary>
public sealed record DiagnosticsRequest(IReadOnlySet<string> Sections, int EventHours);

/// <summary>One part of the diagnostics report. It reads, it never changes anything on the PC.</summary>
public interface IDiagnosticsSection
{
    /// <summary>The section name from the contract (<c>agent</c>, <c>os</c>, ...), also the key in the result.</summary>
    string Name { get; }

    /// <summary>How long this section may take before it is abandoned and reported in <c>errors</c>.</summary>
    TimeSpan Budget { get; }

    /// <summary>The section's data (dictionaries and lists, snake_case keys). May throw: the handler records the error and goes on.</summary>
    Task<object?> CollectAsync(DiagnosticsRequest request, CancellationToken cancellationToken);
}

public static class DiagnosticsSections
{
    public const string Agent = "agent";
    public const string Os = "os";
    public const string Disks = "disks";
    public const string Services = "services";
    public const string Network = "network";
    public const string Events = "events";
    public const string AgentLog = "agent_log";
    public const string Protection = "protection";
    public const string Printing = "printing";

    /// <summary>The contract's sections, in the order they are collected.</summary>
    public static readonly IReadOnlyList<string> All = [Agent, Os, Disks, Services, Network, Events, AgentLog, Protection, Printing];

    public const int DefaultEventHours = 24;
    public const int MinEventHours = 1;
    public const int MaxEventHours = 168;

    public static string Timestamp(DateTimeOffset value) => value.UtcDateTime.ToString("yyyy-MM-dd'T'HH:mm:ss'Z'", System.Globalization.CultureInfo.InvariantCulture);
}

/// <summary>
/// <c>collect_diagnostics</c> (read only): a bounded report about this PC and the agent for the dashboard's "Collect diagnostics" button.
/// Every section runs in its own try/catch and time budget, the whole job in at most <see cref="TotalBudget"/>. Failed sections are listed in
/// <c>errors</c>; the job itself still succeeds. Nothing on the PC changes. Wire contract: <c>dms.diagnostics.v1</c>.
/// </summary>
public sealed class CollectDiagnosticsHandler(IReadOnlyList<IDiagnosticsSection> sections, Func<DateTimeOffset>? clock = null, TimeSpan? totalBudget = null) : IJobHandler
{
    public const string Type = "collect_diagnostics";
    public const string Schema = "dms.diagnostics.v1";

    /// <summary>The whole job is bounded by this.</summary>
    public static readonly TimeSpan DefaultTotalBudget = TimeSpan.FromSeconds(55);

    private readonly Func<DateTimeOffset> _clock = clock ?? (() => DateTimeOffset.UtcNow);
    private readonly TimeSpan _total = totalBudget ?? DefaultTotalBudget;

    public string JobType => Type;

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        DiagnosticsRequest request = ParseRequest(envelope.Payload);
        var result = new Dictionary<string, object?>
        {
            ["schema"] = Schema,
            ["collected_at"] = DiagnosticsSections.Timestamp(_clock()),
        };
        var errors = new List<Dictionary<string, object?>>();

        using var overall = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        overall.CancelAfter(_total);
        // The timer of a section and the job timer can fire in either order; the stopwatch makes "the job limit was reached" exact.
        var started = System.Diagnostics.Stopwatch.StartNew();

        foreach (IDiagnosticsSection section in sections.OrderBy(s => IndexOf(s.Name)))
        {
            if (!request.Sections.Contains(section.Name))
            {
                continue;
            }

            cancellationToken.ThrowIfCancellationRequested();
            if (overall.IsCancellationRequested || started.Elapsed >= _total)
            {
                errors.Add(Error(section.Name, "Skipped: the 60 second limit of the job was reached."));
                continue;
            }

            try
            {
                TimeSpan budget = section.Budget < _total ? section.Budget : _total;
                using var sectionCancellation = CancellationTokenSource.CreateLinkedTokenSource(overall.Token);
                sectionCancellation.CancelAfter(budget);
                // Task.Run: a collector that blocks its thread must not hold the timer back.
                Task<object?> run = Task.Run(() => section.CollectAsync(request, sectionCancellation.Token), CancellationToken.None);
                object? data = await run.WaitAsync(budget + TimeSpan.FromMilliseconds(200), overall.Token).ConfigureAwait(false);
                result[section.Name] = data;
            }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
            {
                throw;
            }
            catch (TimeoutException)
            {
                errors.Add(Error(section.Name, "This section took too long and was stopped."));
            }
            catch (OperationCanceledException)
            {
                errors.Add(Error(section.Name, "This section took too long and was stopped."));
            }
            catch (Exception ex)
            {
                errors.Add(Error(section.Name, ex.Message));
            }
        }

        result["errors"] = errors;
        return ("success", 0, result);
    }

    /// <summary>Reads the payload leniently: unknown or malformed section names are ignored, <c>event_hours</c> is clamped to 1..168.</summary>
    public static DiagnosticsRequest ParseRequest(Dictionary<string, object?>? payload)
    {
        JsonElement root = JsonSerializer.SerializeToElement(payload ?? new Dictionary<string, object?>());
        var wanted = new HashSet<string>(StringComparer.Ordinal);
        if (root.ValueKind == JsonValueKind.Object && root.TryGetProperty("sections", out JsonElement list) && list.ValueKind == JsonValueKind.Array)
        {
            foreach (JsonElement item in list.EnumerateArray())
            {
                if (item.ValueKind == JsonValueKind.String && item.GetString() is { } name)
                {
                    string normalized = name.Trim().ToLowerInvariant();
                    if (DiagnosticsSections.All.Contains(normalized))
                    {
                        wanted.Add(normalized);
                    }
                }
            }
        }

        // Absent, empty or nothing valid: the default, which is everything.
        if (wanted.Count == 0)
        {
            wanted.UnionWith(DiagnosticsSections.All);
        }

        int hours = DiagnosticsSections.DefaultEventHours;
        if (root.ValueKind == JsonValueKind.Object && root.TryGetProperty("event_hours", out JsonElement h))
        {
            if (h.ValueKind == JsonValueKind.Number && h.TryGetDouble(out double value) && !double.IsNaN(value))
            {
                hours = (int)Math.Clamp(Math.Floor(value), DiagnosticsSections.MinEventHours, DiagnosticsSections.MaxEventHours);
            }
            else if (h.ValueKind == JsonValueKind.String && int.TryParse(h.GetString(), out int parsed))
            {
                hours = Math.Clamp(parsed, DiagnosticsSections.MinEventHours, DiagnosticsSections.MaxEventHours);
            }
        }

        return new DiagnosticsRequest(wanted, hours);
    }

    private static int IndexOf(string name)
    {
        for (int i = 0; i < DiagnosticsSections.All.Count; i++)
        {
            if (DiagnosticsSections.All[i] == name)
            {
                return i;
            }
        }

        return int.MaxValue;
    }

    private static Dictionary<string, object?> Error(string section, string message) => new()
    {
        ["section"] = section,
        ["message"] = DiagnosticsRedactor.Redact(message, 200),
    };
}
