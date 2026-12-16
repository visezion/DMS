using System.Diagnostics;
using System.Diagnostics.Eventing.Reader;
using System.Globalization;
using System.Net;
using System.Net.Sockets;
using System.ServiceProcess;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Printing;
using Dms.Agent.Core.Transport;
using Microsoft.Win32;

namespace Dms.Agent.Core.Diagnostics;

/// <summary>The production sources of the diagnostics collectors. Everything here only reads.</summary>
public sealed class WindowsRebootSignals : IRebootSignals
{
    public bool ComponentServicingRebootPending() => KeyExists(@"SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending");

    public bool WindowsUpdateRebootRequired() => KeyExists(@"SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired");

    public bool PendingFileRenameOperations()
    {
        // Only whether the value holds anything; the file names are never read out.
        using RegistryKey? key = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Control\Session Manager");
        return key?.GetValue("PendingFileRenameOperations") is string[] { Length: > 0 } list && list.Any(s => !string.IsNullOrEmpty(s));
    }

    private static bool KeyExists(string path)
    {
        using RegistryKey? key = Registry.LocalMachine.OpenSubKey(path);
        return key is not null;
    }
}

public static class WindowsDiagnosticsFacts
{
    public static OsFacts ReadOs()
    {
        string caption = "Windows";
        string build = string.Empty;
        try
        {
            using RegistryKey? key = Registry.LocalMachine.OpenSubKey(@"SOFTWARE\Microsoft\Windows NT\CurrentVersion");
            caption = key?.GetValue("ProductName") as string ?? caption;
            build = key?.GetValue("CurrentBuildNumber") as string ?? string.Empty;
        }
        catch (Exception)
        {
            // The caption stays generic.
        }

        // Windows 11 still says "Windows 10" in ProductName; its builds start at 22000.
        if (int.TryParse(build, NumberStyles.Integer, CultureInfo.InvariantCulture, out int number) && number >= 22000)
        {
            caption = caption.Replace("Windows 10", "Windows 11", StringComparison.Ordinal);
        }

        DateTimeOffset boot = ReadLastBoot(TimeSpan.FromMilliseconds(1500), QueryLastBootWmi, DateTimeOffset.UtcNow);
        return new OsFacts(caption, build, boot);
    }

    /// <summary>
    /// The real last boot time. Environment.TickCount64 keeps counting across a Fast Startup shutdown (it is a hibernate, not a boot), so
    /// it is only the fallback. The query runs on a pool thread and is abandoned after <paramref name="timeout"/>.
    /// </summary>
    public static DateTimeOffset ReadLastBoot(TimeSpan timeout, Func<DateTimeOffset?> query, DateTimeOffset now)
    {
        DateTimeOffset fallback = now - TimeSpan.FromMilliseconds(Environment.TickCount64);
        try
        {
            Task<DateTimeOffset?> task = Task.Run(query);
            if (task.Wait(timeout) && task.Result is { } boot && boot <= now.AddMinutes(1) && boot > now.AddYears(-30))
            {
                return boot;
            }
        }
        catch (Exception)
        {
            // WMI broken or disabled: the tick count is good enough.
        }

        return fallback;
    }

    private static DateTimeOffset? QueryLastBootWmi()
    {
        using var searcher = new System.Management.ManagementObjectSearcher("SELECT LastBootUpTime FROM Win32_OperatingSystem");
        searcher.Options.Timeout = TimeSpan.FromSeconds(1);
        using System.Management.ManagementObjectCollection rows = searcher.Get();
        foreach (System.Management.ManagementBaseObject row in rows)
        {
            using (row)
            {
                if (row["LastBootUpTime"] is string raw && raw.Length > 0)
                {
                    return new DateTimeOffset(System.Management.ManagementDateTimeConverter.ToDateTime(raw)).ToUniversalTime();
                }
            }
        }

        return null;
    }

    public static IReadOnlyList<DiskFacts> ReadDisks()
    {
        var disks = new List<DiskFacts>();
        foreach (DriveInfo drive in DriveInfo.GetDrives())
        {
            try
            {
                if (drive.DriveType == DriveType.Fixed && drive.IsReady)
                {
                    disks.Add(new DiskFacts(drive.Name.TrimEnd('\\'), drive.TotalSize, drive.AvailableFreeSpace));
                }
            }
            catch (Exception)
            {
                // A drive that went away while looking.
            }
        }

        return disks;
    }

    public static IReadOnlyList<ServiceFacts> ReadServices()
    {
        var services = new List<ServiceFacts>();
        foreach (ServiceController service in ServiceController.GetServices())
        {
            using (service)
            {
                if (!ServicesSection.IsWanted(service.ServiceName))
                {
                    continue;
                }

                string status;
                string start;
                try
                {
                    status = service.Status.ToString().ToLowerInvariant();
                    start = service.StartType switch
                    {
                        ServiceStartMode.Automatic => "automatic",
                        ServiceStartMode.Manual => "manual",
                        ServiceStartMode.Disabled => "disabled",
                        ServiceStartMode.Boot => "boot",
                        ServiceStartMode.System => "system",
                        _ => "unknown",
                    };
                }
                catch (Exception)
                {
                    status = "unknown";
                    start = "unknown";
                }

                services.Add(new ServiceFacts(service.ServiceName, service.DisplayName, status, start));
            }
        }

        return services;
    }

    public static AgentFacts ReadAgent(ResultOutbox? outbox, Func<bool> signatureBypass)
    {
        DateTimeOffset started = DateTimeOffset.UtcNow;
        try
        {
            using Process self = Process.GetCurrentProcess();
            started = new DateTimeOffset(self.StartTime.ToUniversalTime(), TimeSpan.Zero);
        }
        catch (Exception)
        {
            // Unknown start time: now is reported.
        }

        int pending = 0;
        try
        {
            pending = outbox?.PendingCount() ?? 0;
        }
        catch (Exception)
        {
            // The queue could not be counted.
        }

        return new AgentFacts(ApiClient.AgentVersion, started, pending, signatureBypass());
    }
}

/// <summary>Reads Windows event logs with a structured query, newest first, bounded.</summary>
public sealed class WindowsEventLogSource : IEventLogSource
{
    // Formatting a message is the slow part: only the first few records of a (source, id) are formatted, and never more than this many in a read.
    private const int PerKeyMessages = 3;
    private const int MaxFormatted = 400;

    public IReadOnlyList<RawEvent> Read(string log, IReadOnlyCollection<int> levels, DateTimeOffset since, int maxScan, CancellationToken cancellationToken)
    {
        string levelFilter = string.Join(" or ", levels.Select(l => "Level=" + l.ToString(CultureInfo.InvariantCulture)));
        string time = since.UtcDateTime.ToString("yyyy-MM-dd'T'HH:mm:ss.fff'Z'", CultureInfo.InvariantCulture);
        string xpath = $"*[System[({levelFilter}) and TimeCreated[@SystemTime>='{time}']]]";
        var query = new EventLogQuery(log, PathType.LogName, xpath) { ReverseDirection = true, TolerateQueryErrors = true };

        var result = new List<RawEvent>();
        var formattedPerKey = new Dictionary<(string, int), int>();
        int formatted = 0;
        using var reader = new EventLogReader(query);
        for (int scanned = 0; scanned < maxScan; scanned++)
        {
            cancellationToken.ThrowIfCancellationRequested();
            using EventRecord? record = reader.ReadEvent();
            if (record is null)
            {
                break;
            }

            string source = record.ProviderName ?? string.Empty;
            string? message = null;
            var key = (source, record.Id);
            formattedPerKey.TryGetValue(key, out int already);
            if (already < PerKeyMessages && formatted < MaxFormatted)
            {
                formattedPerKey[key] = already + 1;
                formatted++;
                try
                {
                    message = record.FormatDescription();
                }
                catch (Exception)
                {
                    message = null; // the provider's message file is missing
                }
            }

            DateTimeOffset at = record.TimeCreated is { } created ? new DateTimeOffset(created.ToUniversalTime(), TimeSpan.Zero) : since;
            result.Add(new RawEvent(log, source, record.Id, record.Level ?? 2, at, message));
        }

        return result;
    }
}

public sealed class SystemNetworkProbe : INetworkProbe
{
    public async Task<(bool Ok, long Milliseconds)> ResolveAsync(string host, TimeSpan timeout, CancellationToken cancellationToken)
    {
        var watch = Stopwatch.StartNew();
        if (IPAddress.TryParse(host, out _))
        {
            return (true, 0);
        }

        try
        {
            Task<IPAddress[]> lookup = Dns.GetHostAddressesAsync(host, cancellationToken);
            IPAddress[] found = await lookup.WaitAsync(timeout, cancellationToken).ConfigureAwait(false);
            return (found.Length > 0, watch.ElapsedMilliseconds);
        }
        catch (Exception ex) when (ex is not OperationCanceledException || !cancellationToken.IsCancellationRequested)
        {
            return (false, watch.ElapsedMilliseconds);
        }
    }

    public async Task<(bool Ok, long Milliseconds)> ConnectAsync(string host, int port, TimeSpan timeout, CancellationToken cancellationToken)
    {
        var watch = Stopwatch.StartNew();
        using var timeoutSource = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        timeoutSource.CancelAfter(timeout);
        try
        {
            using var client = new TcpClient();
            await client.ConnectAsync(host, port, timeoutSource.Token).ConfigureAwait(false);
            return (true, watch.ElapsedMilliseconds);
        }
        catch (Exception ex) when (ex is not OperationCanceledException || !cancellationToken.IsCancellationRequested)
        {
            return (false, watch.ElapsedMilliseconds);
        }
    }
}

public static class DiagnosticsHandlers
{
    /// <summary>The <c>collect_diagnostics</c> handler with the production sources.</summary>
    /// <param name="serverUrl">The agent's own configured server URL.</param>
    /// <param name="outbox">The result outbox (pending count).</param>
    /// <param name="signatureBypass">Whether the signature bypass is on.</param>
    /// <param name="protectionStatus">The protection status as plain objects, or null when unavailable.</param>
    /// <param name="ledger">The printing ledger.</param>
    public static IEnumerable<IJobHandler> Create(
        Func<string?> serverUrl,
        ResultOutbox? outbox,
        Func<bool> signatureBypass,
        Func<CancellationToken, Task<object?>> protectionStatus,
        PrintLedger? ledger)
    {
        var events = new WindowsEventLogSource();
        yield return new CollectDiagnosticsHandler(
        [
            new AgentSection(() => WindowsDiagnosticsFacts.ReadAgent(outbox, signatureBypass)),
            new OsSection(WindowsDiagnosticsFacts.ReadOs, new WindowsRebootSignals()),
            new DisksSection(WindowsDiagnosticsFacts.ReadDisks),
            new ServicesSection(WindowsDiagnosticsFacts.ReadServices),
            new NetworkSection(serverUrl, new SystemNetworkProbe()),
            new EventsSection(events),
            new AgentLogSection(events),
            new ProtectionSection(protectionStatus),
            new PrintingSection(() => ledger is null ? null : SummarizeLedger(ledger)),
        ]);
    }

    private static object? SummarizeLedger(PrintLedger ledger)
    {
        IReadOnlyList<LedgerPrinter> printers = ledger.Printers;
        return PrintingSection.Summarize(
            printers.Select(p => (p.Kind, p.SettingsUnkept is not { Count: > 0 })),
            ledger.DefaultPrinter is not null,
            ledger.PaperCut.Keys.Count,
            ledger.HasDesired());
    }
}
