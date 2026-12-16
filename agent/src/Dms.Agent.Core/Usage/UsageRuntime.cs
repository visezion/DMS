using System.ComponentModel;
using System.Diagnostics;
using System.Runtime.InteropServices;
using System.Text;
using Dms.Agent.Core.Protection;
using Microsoft.Win32.SafeHandles;

namespace Dms.Agent.Core.Usage;

/// <summary>
/// The processes of interactive sessions, read with the process list and <c>QueryFullProcessImageName</c> on a limited-rights handle
/// (no WMI, no command lines, no window titles, no user names). Processes whose path cannot be read are returned without one.
/// </summary>
public sealed class SystemProcessSource : IProcessSource
{
    private const uint ProcessQueryLimitedInformation = 0x1000;

    public IReadOnlyList<ProcessSample> Snapshot()
    {
        var result = new List<ProcessSample>();
        Process[] all = Process.GetProcesses();
        foreach (Process process in all)
        {
            using (process)
            {
                try
                {
                    if (process.Id <= 4 || process.SessionId == 0)
                    {
                        continue;
                    }

                    using SafeProcessHandle handle = OpenProcess(ProcessQueryLimitedInformation, false, process.Id);
                    if (handle.IsInvalid)
                    {
                        result.Add(new ProcessSample(process.Id, 0, null));
                        continue;
                    }

                    long start = GetProcessTimes(handle, out long created, out _, out _, out _) ? created : 0;
                    result.Add(new ProcessSample(process.Id, start, ImagePath(handle)));
                }
                catch (Exception ex) when (ex is Win32Exception or InvalidOperationException or NotSupportedException)
                {
                    // The process ended while looking, or is protected: not counted.
                }
            }
        }

        return result;
    }

    private static string? ImagePath(SafeProcessHandle handle)
    {
        var buffer = new StringBuilder(1024);
        int size = buffer.Capacity;
        return QueryFullProcessImageName(handle, 0, buffer, ref size) ? buffer.ToString(0, size) : null;
    }

    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern SafeProcessHandle OpenProcess(uint desiredAccess, bool inheritHandle, int processId);

    [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern bool QueryFullProcessImageName(SafeProcessHandle process, int flags, StringBuilder exeName, ref int size);

    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool GetProcessTimes(SafeProcessHandle process, out long creation, out long exit, out long kernel, out long user);
}

/// <summary>
/// Product and publisher from the file version info, cached per path (the cache is bounded; when it is full, new paths are looked up
/// but not cached, old entries stay). Paths on a network share (UNC) or a drive that is not a fixed disk are not looked up at all:
/// reading a version resource there can block the one-minute sampler for a long time.
/// </summary>
public sealed class FileVersionProgramInfoProvider : IProgramInfoProvider
{
    private const int MaxCached = 4000;

    private readonly Dictionary<string, ProgramInfo> _cache = new(StringComparer.OrdinalIgnoreCase);
    private readonly object _sync = new();
    private readonly Func<char, DriveType> _driveType;

    public FileVersionProgramInfoProvider(Func<char, DriveType>? driveType = null)
    {
        _driveType = driveType ?? DefaultDriveType;
    }

    /// <summary>True when the version info of <paramref name="path"/> may be read: a local path on a fixed drive.</summary>
    public static bool IsLookupAllowed(string path, Func<char, DriveType> driveType)
    {
        if (string.IsNullOrEmpty(path))
        {
            return false;
        }

        string p = path;
        if (p.StartsWith(@"\\?\", StringComparison.Ordinal))
        {
            p = p[4..];
            if (p.StartsWith(@"UNC\", StringComparison.OrdinalIgnoreCase))
            {
                return false;
            }
        }
        else if (p.StartsWith(@"\\", StringComparison.Ordinal) || p.StartsWith("//", StringComparison.Ordinal))
        {
            return false; // UNC (\\server\share) and device paths (\\.\)
        }

        if (p.Length < 3 || !char.IsAsciiLetter(p[0]) || p[1] != ':')
        {
            return false;
        }

        try
        {
            return driveType(char.ToUpperInvariant(p[0])) == DriveType.Fixed;
        }
        catch (Exception)
        {
            return false;
        }
    }

    private static DriveType DefaultDriveType(char letter) => new DriveInfo(letter.ToString()).DriveType;

    public ProgramInfo Lookup(string path)
    {
        lock (_sync)
        {
            if (_cache.TryGetValue(path, out ProgramInfo? cached))
            {
                return cached;
            }
        }

        if (!IsLookupAllowed(path, _driveType))
        {
            return new ProgramInfo(null, null);
        }

        ProgramInfo info;
        try
        {
            FileVersionInfo version = FileVersionInfo.GetVersionInfo(path);
            info = new ProgramInfo(Clean(version.ProductName), Clean(version.CompanyName));
        }
        catch (Exception)
        {
            info = new ProgramInfo(null, null);
        }

        lock (_sync)
        {
            if (_cache.Count < MaxCached)
            {
                _cache[path] = info;
            }
        }

        return info;
    }

    private static string? Clean(string? value) => string.IsNullOrWhiteSpace(value) ? null : value.Trim();
}

/// <summary>
/// Runs the usage meter inside the agent service: a sample every minute, a report about every hour. Nothing here may stop or slow the
/// service: every step is caught and logged, and the work is a few milliseconds per sample.
/// </summary>
public sealed class UsageRuntime
{
    public static readonly TimeSpan SampleInterval = TimeSpan.FromSeconds(60);
    public static readonly TimeSpan ReportInterval = TimeSpan.FromHours(1);

    /// <summary>A short wait before the first report, so a PC that just started has something to say and the check-in is not delayed.</summary>
    public static readonly TimeSpan FirstReportDelay = TimeSpan.FromMinutes(5);

    private readonly UsageMeter _meter;
    private readonly UsageReporter _reporter;
    private readonly Action<string, Exception?> _log;
    private readonly Action? _flush;
    private int _started;

    public UsageRuntime(UsageMeter meter, UsageReporter reporter, Action<string, Exception?> log, Action? flush = null)
    {
        _meter = meter;
        _reporter = reporter;
        _log = log;
        _flush = flush;
    }

    private void FlushQuietly()
    {
        try
        {
            _flush?.Invoke();
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            _log("The program usage state could not be saved on stop.", ex);
        }
    }

    public static UsageRuntime CreateDefault(IUsageApi api, Action<string, Exception?> log)
    {
        var store = new UsageStateStore(UsageStateStore.DefaultDirectory(), DirectoryAcl.RestrictToSystemAndAdministrators);
        var meter = new UsageMeter(store, new SystemProcessSource(), new FileVersionProgramInfoProvider(), UsageExclusions.Default());
        return new UsageRuntime(meter, new UsageReporter(store, api), log, store.Flush);
    }

    /// <summary>Starts both loops once per process; they stop with <paramref name="lifetime"/>.</summary>
    public void Start(CancellationToken lifetime)
    {
        if (Interlocked.Exchange(ref _started, 1) == 1)
        {
            return;
        }

        _ = Task.Run(() => SampleLoopAsync(lifetime), CancellationToken.None);
        _ = Task.Run(() => ReportLoopAsync(lifetime), CancellationToken.None);
    }

    private async Task SampleLoopAsync(CancellationToken lifetime)
    {
        while (!lifetime.IsCancellationRequested)
        {
            try
            {
                _meter.Sample();
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                _log("A program usage sample failed; the next one runs in a minute.", ex);
            }

            if (!await DelayAsync(SampleInterval, lifetime).ConfigureAwait(false))
            {
                FlushQuietly();
                return;
            }
        }
    }

    private async Task ReportLoopAsync(CancellationToken lifetime)
    {
        if (!await DelayAsync(FirstReportDelay, lifetime).ConfigureAwait(false))
        {
            return;
        }

        while (!lifetime.IsCancellationRequested)
        {
            try
            {
                UsageSendOutcome outcome = await _reporter.RunOnceAsync(lifetime).ConfigureAwait(false);
                if (outcome is UsageSendOutcome.BackedOff or UsageSendOutcome.Dropped or UsageSendOutcome.Failed)
                {
                    _log($"The program usage report was not accepted ({outcome}); see the usage documentation for what happens next.", null);
                }
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                _log("The program usage report failed; it is tried again in an hour.", ex);
            }

            if (!await DelayAsync(ReportInterval, lifetime).ConfigureAwait(false))
            {
                FlushQuietly();
                return;
            }
        }
    }

    private static async Task<bool> DelayAsync(TimeSpan span, CancellationToken lifetime)
    {
        try
        {
            await Task.Delay(span, lifetime).ConfigureAwait(false);
            return true;
        }
        catch (OperationCanceledException)
        {
            return false;
        }
    }
}
