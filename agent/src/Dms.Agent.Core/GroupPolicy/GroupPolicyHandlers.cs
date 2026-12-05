using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.GroupPolicy;

/// <summary>
/// The agent's Group Policy (Samba AD) jobs: <c>gpo_report</c> (which GPOs applied or were denied, from <c>gpresult /x</c>) and <c>gpo_refresh</c>
/// (<c>gpupdate /target:computer /force</c>, optionally followed by a report). Neither job reboots or logs anybody off.
/// </summary>
public static class GroupPolicyHandlers
{
    public static IEnumerable<IJobHandler> Create(IWtsApi wts)
    {
        var process = new SystemGpoProcess();
        var domain = new SystemDomainInfo();
        var collector = new GpoReportCollector(process, domain, wts);
        yield return new GpoReportHandler(collector, domain);
        yield return new GpoRefreshHandler(process, domain, collector);
    }
}

/// <summary>Collects the computer (and optionally the signed-in domain user) RSoP report. Shared by both handlers.</summary>
public sealed partial class GpoReportCollector
{
    public static readonly TimeSpan GpResultTimeout = TimeSpan.FromMinutes(5);

    private readonly IGpoProcess _process;
    private readonly IDomainInfo _domain;
    private readonly IWtsApi _wts;
    private readonly string _tempDirectory;
    private readonly string _systemDirectory;
    private readonly Func<DateTimeOffset> _clock;

    public GpoReportCollector(IGpoProcess process, IDomainInfo domain, IWtsApi wts, string? tempDirectory = null, string? systemDirectory = null, Func<DateTimeOffset>? clock = null)
    {
        _process = process;
        _domain = domain;
        _wts = wts;
        _tempDirectory = tempDirectory ?? Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "DMS", "Agent", "state", "gpo");
        _systemDirectory = systemDirectory ?? Environment.SystemDirectory;
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
    }

    public string GpResultExe => Path.Combine(_systemDirectory, "gpresult.exe");

    [GeneratedRegex("^[A-Za-z0-9._ -]{1,64}$")]
    private static partial Regex DomainPattern();

    [GeneratedRegex("^[A-Za-z0-9._ $-]{1,104}$")]
    private static partial Regex UserPattern();

    /// <summary>
    /// Returns the report dictionary (contract keys) and, when the computer report could not be produced, the error message
    /// (<c>Report</c> then still carries <c>domain_joined</c> and <c>collected_at</c>).
    /// </summary>
    public async Task<(Dictionary<string, object?> Report, string? Error)> CollectAsync(bool includeUser, CancellationToken ct)
    {
        var report = new Dictionary<string, object?>
        {
            ["schema"] = 1,
            ["collected_at"] = _clock().UtcDateTime.ToString("o"),
            ["domain_joined"] = false,
            ["computer"] = null,
            ["user"] = null,
            ["user_skipped_reason"] = includeUser ? null : "not_requested",
        };

        if (!_domain.IsDomainJoined())
        {
            report["user_skipped_reason"] = includeUser ? "no_domain_user" : "not_requested";
            return (report, null);
        }

        report["domain_joined"] = true;
        Directory.CreateDirectory(_tempDirectory);

        (GpoScopeReport? computer, string? computerError, _) = await RunGpResultAsync(["/scope", "computer"], ct).ConfigureAwait(false);
        if (computer is null)
        {
            return (report, computerError ?? "gpresult did not produce a computer report.");
        }

        report["computer"] = computer.ToDictionary();
        if (includeUser)
        {
            (GpoScopeReport? user, string reason) = await CollectUserAsync(ct).ConfigureAwait(false);
            if (user is not null)
            {
                report["user"] = user.ToDictionary();
                report["user_skipped_reason"] = null;
            }
            else
            {
                report["user_skipped_reason"] = reason;
            }
        }

        return (report, null);
    }

    private async Task<(GpoScopeReport? User, string Reason)> CollectUserAsync(CancellationToken ct)
    {
        WtsSession? session;
        try
        {
            session = FindDomainSession();
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            return (null, "failed");
        }

        if (session is null)
        {
            return (null, "no_domain_user");
        }

        if (!DomainPattern().IsMatch(session.Domain!) || !UserPattern().IsMatch(session.UserName!))
        {
            return (null, "failed");
        }

        (GpoScopeReport? user, string? error, bool noRsop) = await RunGpResultAsync(["/scope", "user", "/user", session.Domain + "\\" + session.UserName], ct).ConfigureAwait(false);
        if (user is not null)
        {
            return (user, string.Empty);
        }

        _ = error;
        return (null, noRsop ? "rsop_unavailable" : "failed");
    }

    /// <summary>The signed-in user (active session first) whose account domain is not this computer.</summary>
    private WtsSession? FindDomainSession()
    {
        IEnumerable<WtsSession> candidates = _wts.EnumerateSessions()
            .Where(s => s.HasUser && !string.IsNullOrWhiteSpace(s.Domain)
                && !string.Equals(s.Domain, _domain.ComputerName, StringComparison.OrdinalIgnoreCase)
                && s.State is WtsConnectState.Active or WtsConnectState.Connected or WtsConnectState.Disconnected);
        return candidates.OrderBy(s => s.State == WtsConnectState.Active ? 0 : 1).FirstOrDefault();
    }

    /// <summary>Runs gpresult for one scope into a random temp file, parses it and always deletes the file.</summary>
    private async Task<(GpoScopeReport? Report, string? Error, bool NoRsop)> RunGpResultAsync(string[] scopeArgs, CancellationToken ct)
    {
        string file = Path.Combine(_tempDirectory, "gpresult-" + Guid.NewGuid().ToString("N") + ".xml");
        try
        {
            var args = new List<string>(scopeArgs) { "/x", file, "/f" };
            GpoProcessResult result = await _process.RunAsync(GpResultExe, args, GpResultTimeout, ct).ConfigureAwait(false);
            if (result.TimedOut)
            {
                return (null, "gpresult timed out after 5 minutes.", false);
            }

            string text = result.StdOut + "\n" + result.StdErr;
            bool noRsop = text.Contains("RSOP", StringComparison.OrdinalIgnoreCase);
            if (!File.Exists(file) || new FileInfo(file).Length == 0)
            {
                return (null, $"gpresult wrote no report (exit code {result.ExitCode}): {GpoRefreshHandler.Excerpt(text, 300)}", noRsop);
            }

            if (result.ExitCode != 0)
            {
                return (null, $"gpresult failed with exit code {result.ExitCode}: {GpoRefreshHandler.Excerpt(text, 300)}", noRsop);
            }

            try
            {
                GpoScopeReport parsed = GpResultParser.ParseFile(file);
                return parsed.Found ? (parsed, null, false) : (null, "gpresult output has no results block.", true);
            }
            catch (Exception ex) when (ex is System.Xml.XmlException or IOException or InvalidOperationException)
            {
                return (null, "gpresult output could not be read: " + ex.Message, false);
            }
        }
        finally
        {
            try
            {
                File.Delete(file);
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                // Best effort; the file name is random and the folder is the agent's own.
            }
        }
    }
}

/// <summary>Payload helpers: only real booleans count, anything else is ignored.</summary>
internal static class GpoPayload
{
    public static bool ReadBool(CommandEnvelopeDto envelope, string name)
    {
        if (!envelope.Payload.TryGetValue(name, out object? value))
        {
            return false;
        }

        return value switch
        {
            bool b => b,
            JsonElement { ValueKind: JsonValueKind.True } => true,
            _ => false,
        };
    }
}

/// <summary><c>gpo_report</c>: read-only report of the Group Policy objects that apply to this computer (and the signed-in domain user).</summary>
public sealed class GpoReportHandler(GpoReportCollector collector, IDomainInfo domain) : IJobHandler
{
    public string JobType => "gpo_report";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        bool includeUser = GpoPayload.ReadBool(envelope, "include_user");
        _ = domain;
        (Dictionary<string, object?> report, string? error) = await collector.CollectAsync(includeUser, cancellationToken).ConfigureAwait(false);
        if (error is not null)
        {
            report["error"] = "gpresult_failed";
            report["message"] = error;
            return ("failed", 1, report);
        }

        return ("success", 0, report);
    }
}

/// <summary><c>gpo_refresh</c>: <c>gpupdate /target:computer /force /wait:600</c> (never /boot or /logoff), then optionally the report.</summary>
public sealed class GpoRefreshHandler(IGpoProcess process, IDomainInfo domain, GpoReportCollector collector, string? systemDirectory = null) : IJobHandler
{
    public static readonly TimeSpan GpUpdateTimeout = TimeSpan.FromMinutes(11);
    private const int ExcerptLimit = 2048;

    public string JobType => "gpo_refresh";

    public string GpUpdateExe => Path.Combine(systemDirectory ?? Environment.SystemDirectory, "gpupdate.exe");

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        bool reportAfter = GpoPayload.ReadBool(envelope, "report_after");
        bool includeUser = GpoPayload.ReadBool(envelope, "include_user");

        var refresh = new Dictionary<string, object?>
        {
            ["ran"] = false,
            ["exit_code"] = null,
            ["output_excerpt"] = string.Empty,
            ["duration_ms"] = 0L,
            ["timed_out"] = false,
        };
        string? failure = null;
        if (domain.IsDomainJoined())
        {
            GpoProcessResult result = await process.RunAsync(GpUpdateExe, ["/target:computer", "/force", "/wait:600"], GpUpdateTimeout, cancellationToken).ConfigureAwait(false);
            refresh["ran"] = true;
            refresh["exit_code"] = result.ExitCode;
            refresh["output_excerpt"] = Excerpt(result.StdOut + (result.StdErr.Length > 0 ? "\n" + result.StdErr : string.Empty), ExcerptLimit);
            refresh["duration_ms"] = result.DurationMs;
            refresh["timed_out"] = result.TimedOut;
            if (result.TimedOut)
            {
                failure = "gpupdate did not finish within 11 minutes and was stopped.";
            }
            else if (result.ExitCode != 0)
            {
                failure = $"gpupdate failed with exit code {result.ExitCode}.";
            }
        }

        Dictionary<string, object?> report;
        string? reportError = null;
        if (reportAfter)
        {
            (report, reportError) = await collector.CollectAsync(includeUser, cancellationToken).ConfigureAwait(false);
        }
        else
        {
            report = new Dictionary<string, object?>
            {
                ["schema"] = 1,
                ["collected_at"] = DateTimeOffset.UtcNow.UtcDateTime.ToString("o"),
                ["domain_joined"] = domain.IsDomainJoined(),
                ["computer"] = null,
                ["user"] = null,
                ["user_skipped_reason"] = "not_requested",
            };
        }

        report["refresh"] = refresh;
        failure ??= reportError;
        if (failure is not null)
        {
            report["error"] = "gpupdate_failed";
            report["message"] = failure;
            return ("failed", 1, report);
        }

        return ("success", 0, report);
    }

    /// <summary>The first <paramref name="limit"/> characters of console output, trimmed, without control characters other than line breaks.</summary>
    internal static string Excerpt(string text, int limit)
    {
        var sb = new StringBuilder();
        foreach (char c in text.Trim())
        {
            if (sb.Length >= limit)
            {
                break;
            }

            if (!char.IsControl(c) || c is '\n' or '\r' or '\t')
            {
                sb.Append(c);
            }
        }

        return sb.ToString().Trim();
    }
}
