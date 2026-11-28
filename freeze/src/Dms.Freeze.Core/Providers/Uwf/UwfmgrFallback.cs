using System.Text.RegularExpressions;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers.Uwf;

/// <summary>What could be extracted from <c>uwfmgr.exe</c> text output. Everything unparsed stays <c>null</c>.</summary>
internal sealed class UwfmgrConfig
{
    public bool? FilterCurrent { get; set; }
    public bool? FilterNext { get; set; }
    public bool? ServicingCurrent { get; set; }
    public bool? ServicingNext { get; set; }
    public OverlayType? OverlayTypeCurrent { get; set; }
    public OverlayType? OverlayTypeNext { get; set; }
    public int? OverlayMaxCurrent { get; set; }
    public int? OverlayMaxNext { get; set; }
    public int? WarningThresholdCurrent { get; set; }
    public int? CriticalThresholdCurrent { get; set; }

    /// <summary>Volume state per drive. The key <c>?</c> holds a state that was printed without a volume heading.</summary>
    public Dictionary<string, (bool? Current, bool? Next)> Volumes { get; } = new(StringComparer.OrdinalIgnoreCase);
}

/// <summary>
/// Defensive parser for <c>uwfmgr.exe get-config</c> / <c>volume get-config</c> output.
/// <para>
/// The exact text format of uwfmgr is NOT documented by Microsoft (the reference lists the commands, not their output),
/// so this parser trusts nothing it cannot anchor: it only accepts <c>Label: Value</c> lines that appear below a
/// "Current Session" / "Next Session" heading, matches labels exactly (not substrings), accepts only exact value tokens
/// (<c>ON</c>/<c>OFF</c>, <c>Protected</c>/<c>Unprotected</c>, <c>RAM</c>/<c>DISK</c>) and returns <c>null</c> for everything
/// else. It never picks "the first on/off-like word anywhere in the output" (a defect of the previous implementation).
/// </para>
/// </summary>
internal static partial class UwfmgrTextParser
{
    public static UwfmgrConfig Parse(string? text)
    {
        var config = new UwfmgrConfig();
        if (string.IsNullOrWhiteSpace(text))
        {
            return config;
        }

        bool? session = null; // true = current, false = next, null = not under a session heading
        string? volume = null;

        foreach (string rawLine in text.Replace("\r", string.Empty).Split('\n'))
        {
            string line = rawLine.Trim();
            if (line.Length == 0)
            {
                continue;
            }

            Match heading = SessionHeading().Match(line);
            if (heading.Success)
            {
                session = heading.Groups[1].Value.Equals("current", StringComparison.OrdinalIgnoreCase);
                volume = null;
                continue;
            }

            if (session is null)
            {
                continue;
            }

            Match volumeHeading = VolumeHeading().Match(line);
            if (volumeHeading.Success)
            {
                volume = volumeHeading.Groups[1].Value.ToUpperInvariant();
                continue;
            }

            int split = line.IndexOfAny([':', '=']);
            if (split <= 0 || split == line.Length - 1)
            {
                continue;
            }

            string label = Regex.Replace(line[..split].Trim().ToLowerInvariant(), @"\s+", " ");
            string value = line[(split + 1)..].Trim();
            bool isCurrent = session.Value;

            switch (label)
            {
                case "filter state":
                case "filter":
                    Assign(isCurrent, ParseOnOff(value), v => config.FilterCurrent = v, v => config.FilterNext = v);
                    break;
                case "servicing state":
                case "servicing":
                    Assign(isCurrent, ParseOnOff(value), v => config.ServicingCurrent = v, v => config.ServicingNext = v);
                    break;
                case "volume state":
                    {
                        bool? parsed = ParseProtected(value);
                        string key = volume ?? "?";
                        config.Volumes.TryGetValue(key, out (bool? Current, bool? Next) existing);
                        config.Volumes[key] = isCurrent ? (parsed, existing.Next) : (existing.Current, parsed);
                        break;
                    }

                case "type":
                case "overlay type":
                    {
                        OverlayType? type = ParseOverlayType(value);
                        if (isCurrent)
                        {
                            config.OverlayTypeCurrent = type;
                        }
                        else
                        {
                            config.OverlayTypeNext = type;
                        }

                        break;
                    }

                case "maximum size":
                case "max size":
                case "size":
                    if (isCurrent)
                    {
                        config.OverlayMaxCurrent = ParseMegabytes(value);
                    }
                    else
                    {
                        config.OverlayMaxNext = ParseMegabytes(value);
                    }

                    break;
                case "warning threshold" when isCurrent:
                    config.WarningThresholdCurrent = ParseMegabytes(value);
                    break;
                case "critical threshold" when isCurrent:
                    config.CriticalThresholdCurrent = ParseMegabytes(value);
                    break;
            }
        }

        return config;
    }

    /// <summary>Exactly <c>ON</c> or <c>OFF</c> (case-insensitive, optional trailing period); anything else is unknown.</summary>
    public static bool? ParseOnOff(string? value)
    {
        string token = (value ?? string.Empty).Trim().TrimEnd('.').ToLowerInvariant();
        return token switch { "on" => true, "off" => false, _ => null };
    }

    /// <summary>Exactly <c>Protected</c> / <c>Unprotected</c> / <c>Not protected</c>; anything else is unknown.</summary>
    public static bool? ParseProtected(string? value)
    {
        string token = (value ?? string.Empty).Trim().TrimEnd('.').ToLowerInvariant();
        return token switch
        {
            "protected" => true,
            "unprotected" or "not protected" => false,
            _ => null,
        };
    }

    public static OverlayType? ParseOverlayType(string? value)
    {
        string token = (value ?? string.Empty).Trim().TrimEnd('.').ToLowerInvariant();
        return token switch { "ram" => OverlayType.Ram, "disk" => OverlayType.Disk, _ => null };
    }

    /// <summary>Accepts <c>1024</c> or <c>1024 MB</c> (and nothing else).</summary>
    public static int? ParseMegabytes(string? value)
    {
        Match match = Megabytes().Match((value ?? string.Empty).Trim());
        return match.Success && int.TryParse(match.Groups[1].Value, out int mb) ? mb : null;
    }

    private static void Assign(bool isCurrent, bool? value, Action<bool?> current, Action<bool?> next)
    {
        if (isCurrent)
        {
            current(value);
        }
        else
        {
            next(value);
        }
    }

    [GeneratedRegex(@"^(current|next)\s+session(?:\s+settings)?\s*:?$", RegexOptions.IgnoreCase | RegexOptions.CultureInvariant)]
    private static partial Regex SessionHeading();

    [GeneratedRegex(@"^(?:volume\s*[:=]?\s*)?([A-Za-z]:)\s*(?:\{[0-9A-Fa-f\-]+\}|\\\\\?\\Volume\{[0-9A-Fa-f\-]+\}\\?)?\s*$", RegexOptions.IgnoreCase | RegexOptions.CultureInvariant)]
    private static partial Regex VolumeHeading();

    [GeneratedRegex(@"^(\d{1,9})(?:\s*MB)?$", RegexOptions.IgnoreCase | RegexOptions.CultureInvariant)]
    private static partial Regex Megabytes();
}

/// <summary>
/// <c>uwfmgr.exe</c> as a fallback for the CIM path: documented commands only (Microsoft Learn "uwfmgr.exe"). Used when
/// PowerShell/CIM cannot be used or a CIM call fails; every result is still verified by a readback by the caller.
/// </summary>
internal sealed class UwfmgrFallback
{
    private static readonly TimeSpan CommandTimeout = TimeSpan.FromSeconds(60);

    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;

    public UwfmgrFallback(IProcessRunner runner, IPlatform platform)
    {
        _runner = runner;
        _platform = platform;
    }

    public string ExecutablePath => Path.Combine(_platform.SystemDirectory, "uwfmgr.exe");

    public async Task<ProviderOpResult> RunAsync(string stepName, IReadOnlyList<string> arguments, CancellationToken cancellationToken)
    {
        ProcessResult result = await _runner
            .RunAsync(new ProcessRequest(ExecutablePath, arguments, CommandTimeout), cancellationToken)
            .ConfigureAwait(false);
        return Interpret(stepName, result);
    }

    internal static ProviderOpResult Interpret(string stepName, ProcessResult result)
    {
        if (!result.Started)
        {
            return ProviderOpResult.Fail(ErrorCodes.ProviderUnavailable, $"uwfmgr.exe could not be started: {result.StartError}",
                [new ProviderStep(stepName, false, result.StartError)]);
        }

        if (result.TimedOut)
        {
            return ProviderOpResult.Fail(ErrorCodes.Timeout, "uwfmgr.exe timed out", [new ProviderStep(stepName, false, "timeout")]);
        }

        string detail = Summarize(result);
        if (result.ExitCode == 0)
        {
            return ProviderOpResult.Ok([new ProviderStep(stepName, true, detail)]);
        }

        // 5 and 0x80070005 are ERROR_ACCESS_DENIED.
        bool denied = result.ExitCode is 5 or unchecked((int)0x80070005);
        string text = $"{result.StandardOutput} {result.StandardError}";
        bool alreadyThere = text.Contains("already", StringComparison.OrdinalIgnoreCase)
            || text.Contains("duplicate", StringComparison.OrdinalIgnoreCase);
        if (alreadyThere && stepName.Contains("add-exclusion", StringComparison.Ordinal))
        {
            return ProviderOpResult.Ok([new ProviderStep(stepName, true, "already present")]);
        }

        return ProviderOpResult.Fail(denied ? ErrorCodes.NotElevated : ErrorCodes.InternalError,
            $"uwfmgr {stepName} failed (exit {result.ExitCode}): {detail}",
            [new ProviderStep(stepName, false, detail)]);
    }

    internal static string Summarize(ProcessResult result)
    {
        string text = (result.StandardError + " " + result.StandardOutput).Replace('\r', ' ').Replace('\n', ' ').Trim();
        text = Regex.Replace(text, @"\s+", " ");
        return text.Length <= 300 ? text : text[..300] + "...";
    }

    /// <summary>Reads what the text parser can understand. Exclusions are not parsed from text and stay unknown.</summary>
    public async Task<ProviderState> ReadAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken)
    {
        ProcessResult config = await _runner
            .RunAsync(new ProcessRequest(ExecutablePath, ["get-config"], CommandTimeout), cancellationToken)
            .ConfigureAwait(false);
        if (!config.Started || config.TimedOut || config.ExitCode != 0)
        {
            string why = !config.Started ? config.StartError ?? "not started" : config.TimedOut ? "timeout" : $"exit {config.ExitCode}: {Summarize(config)}";
            return ProviderState.Failure("uwf", $"uwfmgr get-config failed ({why})", "uwfmgr");
        }

        UwfmgrConfig parsed = UwfmgrTextParser.Parse(config.StandardOutput);
        var issues = new List<string> { "state read through uwfmgr.exe text output (format not documented by Microsoft); exclusions are not available" };

        var volumeStates = new List<VolumeProviderState>();
        foreach (string drive in volumes.Select(v => v.ToUpperInvariant()).Distinct())
        {
            ProcessResult volume = await _runner
                .RunAsync(new ProcessRequest(ExecutablePath, ["volume", "get-config", drive], CommandTimeout), cancellationToken)
                .ConfigureAwait(false);

            (bool? Current, bool? Next) state = (null, null);
            if (volume.Started && !volume.TimedOut && volume.ExitCode == 0)
            {
                UwfmgrConfig volumeConfig = UwfmgrTextParser.Parse(volume.StandardOutput);
                if (!volumeConfig.Volumes.TryGetValue(drive, out state) && volumeConfig.Volumes.Count == 1)
                {
                    state = volumeConfig.Volumes.Values.First();
                }
            }
            else
            {
                issues.Add($"volume {drive}: uwfmgr volume get-config failed");
            }

            if (state.Current is null || state.Next is null)
            {
                issues.Add($"volume {drive}: protection state could not be parsed");
            }

            volumeStates.Add(new VolumeProviderState(drive, state.Current, state.Next));
        }

        if (parsed.FilterCurrent is null && parsed.FilterNext is null)
        {
            return ProviderState.Failure("uwf", "uwfmgr get-config output could not be understood (no filter state found)", "uwfmgr");
        }

        return new ProviderState
        {
            ProviderId = "uwf",
            Outcome = ProbeOutcome.Partial,
            Source = "uwfmgr",
            FilterCurrent = parsed.FilterCurrent,
            FilterNext = parsed.FilterNext,
            Volumes = volumeStates,
            Overlay = new OverlayProviderState
            {
                CurrentType = parsed.OverlayTypeCurrent,
                NextType = parsed.OverlayTypeNext,
                CurrentMaxSizeMb = parsed.OverlayMaxCurrent,
                NextMaxSizeMb = parsed.OverlayMaxNext,
                WarningThresholdMb = parsed.WarningThresholdCurrent,
                CriticalThresholdMb = parsed.CriticalThresholdCurrent,
            },
            Servicing = new ServicingProviderState(parsed.ServicingCurrent, parsed.ServicingNext),
            Issues = issues,
        };
    }
}
