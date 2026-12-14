namespace Dms.Agent.Core.Diagnostics;

// ---- Sources: the small seams the collectors read through (Windows implementations in WindowsDiagnosticsSources.cs, fakes in tests). ----

public sealed record AgentFacts(string Version, DateTimeOffset ServiceStartedAt, int OutboxPending, bool SignatureBypass);

public sealed record OsFacts(string Caption, string Build, DateTimeOffset LastBootAt);

public sealed record DiskFacts(string Drive, long TotalBytes, long FreeBytes);

public sealed record ServiceFacts(string Name, string DisplayName, string Status, string StartType);

/// <summary>The three standard "restart needed" signals of Windows. Only whether they are set; never the file names behind them.</summary>
public interface IRebootSignals
{
    bool ComponentServicingRebootPending();

    bool WindowsUpdateRebootRequired();

    bool PendingFileRenameOperations();
}

public sealed record RawEvent(string Log, string Source, int EventId, int Level, DateTimeOffset At, string? Message);

public interface IEventLogSource
{
    /// <summary>
    /// Records of the log with one of <paramref name="levels"/> (1 critical, 2 error, 3 warning) since <paramref name="since"/>, newest first, at most
    /// <paramref name="maxScan"/> records looked at. <c>Message</c> may be null for records the source did not format (it formats only some).
    /// </summary>
    IReadOnlyList<RawEvent> Read(string log, IReadOnlyCollection<int> levels, DateTimeOffset since, int maxScan, CancellationToken cancellationToken);
}

public interface INetworkProbe
{
    /// <summary>Resolves <paramref name="host"/>; false when it does not resolve or takes longer than <paramref name="timeout"/>. Milliseconds taken.</summary>
    Task<(bool Ok, long Milliseconds)> ResolveAsync(string host, TimeSpan timeout, CancellationToken cancellationToken);

    /// <summary>Opens (and closes) a TCP connection to the host and port.</summary>
    Task<(bool Ok, long Milliseconds)> ConnectAsync(string host, int port, TimeSpan timeout, CancellationToken cancellationToken);
}

// ---- Collectors ----

public sealed class AgentSection(Func<AgentFacts> facts) : IDiagnosticsSection
{
    public string Name => DiagnosticsSections.Agent;

    public TimeSpan Budget => TimeSpan.FromSeconds(5);

    public Task<object?> CollectAsync(DiagnosticsRequest request, CancellationToken cancellationToken)
    {
        AgentFacts f = facts();
        return Task.FromResult<object?>(new Dictionary<string, object?>
        {
            ["version"] = DiagnosticsRedactor.Redact(f.Version, 50),
            ["service_started_at"] = DiagnosticsSections.Timestamp(f.ServiceStartedAt),
            ["outbox_pending"] = f.OutboxPending,
            ["signature_bypass"] = f.SignatureBypass,
        });
    }
}

public sealed class OsSection(Func<OsFacts> facts, IRebootSignals reboot, Func<DateTimeOffset>? clock = null) : IDiagnosticsSection
{
    private readonly Func<DateTimeOffset> _clock = clock ?? (() => DateTimeOffset.UtcNow);

    public string Name => DiagnosticsSections.Os;

    public TimeSpan Budget => TimeSpan.FromSeconds(8);

    public Task<object?> CollectAsync(DiagnosticsRequest request, CancellationToken cancellationToken)
    {
        OsFacts f = facts();
        var reasons = new List<string>();
        if (Probe(reboot.WindowsUpdateRebootRequired))
        {
            reasons.Add("windows_update");
        }

        if (Probe(reboot.ComponentServicingRebootPending))
        {
            reasons.Add("component_servicing");
        }

        if (Probe(reboot.PendingFileRenameOperations))
        {
            reasons.Add("file_rename");
        }

        double uptime = Math.Max(0, (_clock() - f.LastBootAt).TotalHours);
        return Task.FromResult<object?>(new Dictionary<string, object?>
        {
            ["caption"] = DiagnosticsRedactor.Redact(f.Caption, 120),
            ["build"] = DiagnosticsRedactor.Redact(f.Build, 40),
            ["last_boot_at"] = DiagnosticsSections.Timestamp(f.LastBootAt),
            ["uptime_hours"] = Math.Round(uptime, 1),
            ["pending_reboot"] = reasons.Count > 0,
            ["pending_reboot_reasons"] = reasons,
        });
    }

    // One unreadable signal must not hide the others.
    private static bool Probe(Func<bool> signal)
    {
        try
        {
            return signal();
        }
        catch (Exception)
        {
            return false;
        }
    }
}

public sealed class DisksSection(Func<IReadOnlyList<DiskFacts>> disks) : IDiagnosticsSection
{
    public string Name => DiagnosticsSections.Disks;

    public TimeSpan Budget => TimeSpan.FromSeconds(8);

    public Task<object?> CollectAsync(DiagnosticsRequest request, CancellationToken cancellationToken) =>
        Task.FromResult<object?>(disks().Take(32).Select(d => new Dictionary<string, object?>
        {
            ["drive"] = DiagnosticsRedactor.Redact(d.Drive, 8),
            ["total_bytes"] = d.TotalBytes,
            ["free_bytes"] = d.FreeBytes,
        }).ToList());
}

public sealed class ServicesSection(Func<IReadOnlyList<ServiceFacts>> services) : IDiagnosticsSection
{
    /// <summary>The services that are listed (besides every service whose name starts with "Dms"): the DMS agent and engine, and what the agent relies on.</summary>
    public static readonly IReadOnlySet<string> Wanted = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
    {
        "DMSAgent", "DMS Agent", "DmsFreeze", "Spooler", "wuauserv", "BITS", "W32Time", "Dnscache", "LanmanWorkstation", "Winmgmt",
    };

    public string Name => DiagnosticsSections.Services;

    public TimeSpan Budget => TimeSpan.FromSeconds(10);

    public static bool IsWanted(string name) => Wanted.Contains(name) || name.StartsWith("Dms", StringComparison.OrdinalIgnoreCase);

    public Task<object?> CollectAsync(DiagnosticsRequest request, CancellationToken cancellationToken) =>
        Task.FromResult<object?>(services()
            .Where(s => IsWanted(s.Name))
            .OrderBy(s => s.Name, StringComparer.OrdinalIgnoreCase)
            .Take(50)
            .Select(s => new Dictionary<string, object?>
            {
                ["name"] = DiagnosticsRedactor.Redact(s.Name, 100),
                ["display_name"] = DiagnosticsRedactor.Redact(s.DisplayName, 150),
                ["status"] = s.Status,
                ["start_type"] = s.StartType,
            }).ToList());
}

/// <summary>DNS and TCP reachability of the server this agent is configured for (host and port come from its own configuration).</summary>
public sealed class NetworkSection(Func<string?> serverUrl, INetworkProbe probe) : IDiagnosticsSection
{
    public static readonly TimeSpan ProbeTimeout = TimeSpan.FromSeconds(3);

    public string Name => DiagnosticsSections.Network;

    public TimeSpan Budget => TimeSpan.FromSeconds(10);

    public async Task<object?> CollectAsync(DiagnosticsRequest request, CancellationToken cancellationToken)
    {
        string? raw = serverUrl();
        if (!Uri.TryCreate(raw, UriKind.Absolute, out Uri? uri) || string.IsNullOrEmpty(uri.Host))
        {
            throw new InvalidOperationException("The agent has no valid server URL configured.");
        }

        string host = uri.Host;
        int port = uri.Port > 0 ? uri.Port : (string.Equals(uri.Scheme, "https", StringComparison.OrdinalIgnoreCase) ? 443 : 80);

        (bool dnsOk, long dnsMs) = await probe.ResolveAsync(host, ProbeTimeout, cancellationToken).ConfigureAwait(false);
        (bool tcpOk, long tcpMs) = (false, 0);
        if (dnsOk)
        {
            (tcpOk, tcpMs) = await probe.ConnectAsync(host, port, ProbeTimeout, cancellationToken).ConfigureAwait(false);
        }

        return new Dictionary<string, object?>
        {
            ["server_host"] = host,
            ["dns_ok"] = dnsOk,
            ["dns_ms"] = dnsMs,
            ["tcp_ok"] = tcpOk,
            ["tcp_ms"] = tcpMs,
        };
    }
}

/// <summary>Critical and error events of the System and Application logs, grouped by log, source and id, the most frequent 40.</summary>
public sealed class EventsSection(IEventLogSource source, Func<DateTimeOffset>? clock = null) : IDiagnosticsSection
{
    public const int MaxScanPerLog = 5000;
    public const int MaxGroups = 40;
    public static readonly string[] Logs = ["System", "Application"];

    private readonly Func<DateTimeOffset> _clock = clock ?? (() => DateTimeOffset.UtcNow);

    public string Name => DiagnosticsSections.Events;

    public TimeSpan Budget => TimeSpan.FromSeconds(30);

    public Task<object?> CollectAsync(DiagnosticsRequest request, CancellationToken cancellationToken)
    {
        DateTimeOffset since = _clock().AddHours(-request.EventHours);
        var all = new List<RawEvent>();
        Exception? firstFailure = null;
        int failed = 0;
        foreach (string log in Logs)
        {
            cancellationToken.ThrowIfCancellationRequested();
            // One unreadable log (access denied, disabled) must not hide the other; only when none can be read the section fails.
            try
            {
                all.AddRange(source.Read(log, [1, 2], since, MaxScanPerLog, cancellationToken));
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                failed++;
                firstFailure ??= ex;
            }
        }

        if (failed == Logs.Length && firstFailure is not null)
        {
            throw firstFailure;
        }

        return Task.FromResult<object?>(Group(all));
    }

    public static List<Dictionary<string, object?>> Group(IEnumerable<RawEvent> events)
    {
        var groups = new Dictionary<(string Log, string Source, int Id), List<RawEvent>>();
        foreach (RawEvent e in events)
        {
            (string, string, int) key = (e.Log, e.Source, e.EventId);
            if (!groups.TryGetValue(key, out List<RawEvent>? list))
            {
                list = [];
                groups[key] = list;
            }

            list.Add(e);
        }

        return groups
            .OrderByDescending(g => g.Value.Count)
            .ThenByDescending(g => g.Value.Max(e => e.At))
            .ThenBy(g => g.Key.Log, StringComparer.Ordinal)
            .ThenBy(g => g.Key.Source, StringComparer.Ordinal)
            .ThenBy(g => g.Key.Id)
            .Take(MaxGroups)
            .Select(g =>
            {
                List<RawEvent> items = g.Value;
                RawEvent latest = items.OrderByDescending(e => e.At).First();
                // The first message text of the group (the newest record that has one).
                string? message = items.OrderByDescending(e => e.At).Select(e => e.Message).FirstOrDefault(m => !string.IsNullOrWhiteSpace(m));
                return new Dictionary<string, object?>
                {
                    ["log"] = g.Key.Log,
                    ["source"] = DiagnosticsRedactor.Redact(g.Key.Source, 100),
                    ["event_id"] = g.Key.Id,
                    ["level"] = items.Any(e => e.Level == 1) ? "critical" : "error",
                    ["count"] = items.Count,
                    ["last_at"] = DiagnosticsSections.Timestamp(latest.At),
                    ["message"] = DiagnosticsRedactor.Redact(message, 300),
                };
            })
            .ToList();
    }
}

/// <summary>The last 50 warning and error lines the agent itself wrote (its own source in the Application log).</summary>
public sealed class AgentLogSection(IEventLogSource source, Func<DateTimeOffset>? clock = null) : IDiagnosticsSection
{
    public const int MaxLines = 50;
    public const int MaxScan = 2000;
    public static readonly TimeSpan Lookback = TimeSpan.FromDays(7);

    private readonly Func<DateTimeOffset> _clock = clock ?? (() => DateTimeOffset.UtcNow);

    public string Name => DiagnosticsSections.AgentLog;

    public TimeSpan Budget => TimeSpan.FromSeconds(15);

    /// <summary>The event sources the agent's logger writes under (the hosting default, the service name, the DMS names).</summary>
    public static bool IsAgentSource(string source) =>
        source.StartsWith("Dms", StringComparison.OrdinalIgnoreCase)
        || source.StartsWith("DMS", StringComparison.Ordinal);

    /// <summary>The event is the agent's: one of its own sources, or a .NET Runtime event whose text names the agent (so other .NET apps' crashes are not collected).</summary>
    public static bool IsAgentEvent(string source, string? message) =>
        IsAgentSource(source)
        || (source.Equals(".NET Runtime", StringComparison.OrdinalIgnoreCase)
            && message is not null
            && (message.Contains("Dms.", StringComparison.OrdinalIgnoreCase) || message.Contains("Dms.Agent.Service", StringComparison.OrdinalIgnoreCase)));

    public Task<object?> CollectAsync(DiagnosticsRequest request, CancellationToken cancellationToken)
    {
        IReadOnlyList<RawEvent> events = source.Read("Application", [1, 2, 3], _clock() - Lookback, MaxScan, cancellationToken);
        List<Dictionary<string, object?>> lines = events
            .Where(e => IsAgentEvent(e.Source, e.Message) && e.Level is >= 1 and <= 3)
            .OrderByDescending(e => e.At)
            .Take(MaxLines)
            .Select(e => new Dictionary<string, object?>
            {
                ["at"] = DiagnosticsSections.Timestamp(e.At),
                ["level"] = e.Level == 3 ? "warning" : "error",
                ["message"] = DiagnosticsRedactor.Redact(e.Message, 300),
            })
            .ToList();
        return Task.FromResult<object?>(lines);
    }
}

/// <summary>The protection status the agent already collects for check-ins; null when the protection engine is not available.</summary>
public sealed class ProtectionSection(Func<CancellationToken, Task<object?>> status) : IDiagnosticsSection
{
    public string Name => DiagnosticsSections.Protection;

    public TimeSpan Budget => TimeSpan.FromSeconds(20);

    public async Task<object?> CollectAsync(DiagnosticsRequest request, CancellationToken cancellationToken) =>
        await status(cancellationToken).ConfigureAwait(false);
}

/// <summary>A small summary of the printing ledger (counts and kinds; no printer addresses or settings).</summary>
public sealed class PrintingSection(Func<object?> summary) : IDiagnosticsSection
{
    public string Name => DiagnosticsSections.Printing;

    public TimeSpan Budget => TimeSpan.FromSeconds(5);

    public Task<object?> CollectAsync(DiagnosticsRequest request, CancellationToken cancellationToken) => Task.FromResult(summary());

    /// <summary>Summarizes ledger printers: how many, by kind, whether a default is managed, the PaperCut keys.</summary>
    public static Dictionary<string, object?> Summarize(IEnumerable<(string Kind, bool SettingsKept)> printers, bool defaultManaged, int paperCutKeys, bool desiredStatePresent)
    {
        List<(string Kind, bool SettingsKept)> list = printers.ToList();
        return new Dictionary<string, object?>
        {
            ["managed_printers"] = list.Count,
            ["by_kind"] = list.GroupBy(p => p.Kind, StringComparer.OrdinalIgnoreCase).OrderBy(g => g.Key, StringComparer.OrdinalIgnoreCase)
                .ToDictionary(g => DiagnosticsRedactor.Redact(g.Key, 30), g => (object?)g.Count()),
            ["settings_not_kept"] = list.Count(p => !p.SettingsKept),
            ["default_printer_managed"] = defaultManaged,
            ["papercut_keys"] = paperCutKeys,
            ["desired_state_present"] = desiredStatePresent,
        };
    }
}
