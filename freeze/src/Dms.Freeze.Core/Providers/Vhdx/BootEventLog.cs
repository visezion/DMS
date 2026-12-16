using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>
/// Reads the running child's own System event log. Each child keeps its own <c>Windows\System32\winevt\Logs</c> inside the differencing disk, so a freshly created
/// child has no "the operating system started" event after the time it was created, and every boot from it adds one. That makes the number of boots of the running
/// child visible even when the engine was not running during one of them.
/// </summary>
public interface IBootEventLog
{
    /// <summary>
    /// The number of <c>Microsoft-Windows-Kernel-General</c> event 12 ("the operating system started") written after <paramref name="after"/> (at most
    /// <paramref name="maxEvents"/> are counted); <see cref="BootEventCount.Count"/> is <c>null</c> when it could not be read (never a guess), with the reason in
    /// <see cref="BootEventCount.Problem"/>.
    /// </summary>
    Task<BootEventCount> CountOsStartsAsync(DateTimeOffset after, int maxEvents, TimeSpan timeout, CancellationToken cancellationToken);
}

/// <summary>The answer of <see cref="IBootEventLog"/>: a number, or why there is none.</summary>
public sealed record BootEventCount(int? Count, string? Problem = null);

/// <summary>The real reader: <c>wevtutil qe</c> on the System log (bounded count, bounded time, errors are "unknown").</summary>
public sealed class WindowsBootEventLog : IBootEventLog
{
    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;

    public WindowsBootEventLog(IProcessRunner runner, IPlatform platform)
    {
        _runner = runner;
        _platform = platform;
    }

    /// <summary>The XPath query for the events after <paramref name="after"/> (UTC, as the event log wants it).</summary>
    internal static string Query(DateTimeOffset after) =>
        "*[System[Provider[@Name='Microsoft-Windows-Kernel-General'] and EventID=12 and TimeCreated[@SystemTime>'"
        + after.UtcDateTime.ToString("yyyy-MM-dd'T'HH:mm:ss.fff'Z'", System.Globalization.CultureInfo.InvariantCulture) + "']]]";

    public async Task<BootEventCount> CountOsStartsAsync(DateTimeOffset after, int maxEvents, TimeSpan timeout, CancellationToken cancellationToken)
    {
        try
        {
            string exe = Path.Combine(_platform.SystemDirectory, "wevtutil.exe");
            ProcessResult result = await _runner.RunAsync(
                new ProcessRequest(exe, ["qe", "System", "/q:" + Query(after), "/c:" + maxEvents, "/f:xml"], timeout), cancellationToken).ConfigureAwait(false);
            if (!result.Started)
            {
                return new BootEventCount(null, "wevtutil could not be started: " + result.StartError);
            }

            if (result.TimedOut)
            {
                return new BootEventCount(null, $"wevtutil did not finish within {(int)timeout.TotalSeconds} seconds");
            }

            if (result.ExitCode != 0)
            {
                string error = result.StandardError.Trim();
                return new BootEventCount(null, $"wevtutil exit code {result.ExitCode}: " + (error.Length > 200 ? error[..200] : error));
            }

            // One <Event ...> element per event (the output has no root element); nothing found is an empty output, which is a real "0".
            return new BootEventCount(CountEvents(result.StandardOutput));
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            return new BootEventCount(null, "wevtutil failed: " + ex.Message);
        }
    }

    internal static int CountEvents(string xml)
    {
        int count = 0;
        int index = 0;
        while ((index = xml.IndexOf("<Event ", index, StringComparison.Ordinal)) >= 0)
        {
            count++;
            index += 7;
        }

        return count;
    }
}
