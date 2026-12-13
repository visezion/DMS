using System.Text.Json;
using Dms.Agent.Core.Printing;
using Dms.Agent.Core.Protection;

namespace Dms.Agent.Tests.Printing;

internal sealed class FakePrintPlatform : IPrintPlatform
{
    public List<PlatformPrinter> Printers { get; } = [];
    public List<string> Connections { get; } = [];
    public List<string> Calls { get; } = [];
    public HashSet<string> Drivers { get; } = new(StringComparer.OrdinalIgnoreCase) { "Generic / Text Only", "HP Universal Printing PCL 6" };
    public HashSet<string> FailingNames { get; } = new(StringComparer.OrdinalIgnoreCase);
    public bool ListThrows { get; set; }

    public Task<IReadOnlyList<PlatformPrinter>> ListPrintersAsync(CancellationToken ct)
    {
        if (ListThrows)
        {
            throw new InvalidOperationException("spooler is not running");
        }

        return Task.FromResult<IReadOnlyList<PlatformPrinter>>(Printers.ToList());
    }

    public Task<IReadOnlyList<string>> ListMachineConnectionsAsync(CancellationToken ct) => Task.FromResult<IReadOnlyList<string>>(Connections.ToList());

    public Task<PlatformResult> AddMachineConnectionAsync(string host, string queue, CancellationToken ct)
    {
        Calls.Add($"ga {host} {queue}");
        Connections.Add($"\\\\{host}\\{queue}");
        return Task.FromResult(PlatformResult.Success);
    }

    public Task<PlatformResult> RemoveMachineConnectionAsync(string host, string queue, CancellationToken ct)
    {
        Calls.Add($"gd {host} {queue}");
        Connections.RemoveAll(c => c.Equals($"\\\\{host}\\{queue}", StringComparison.OrdinalIgnoreCase));
        return Task.FromResult(PlatformResult.Success);
    }

    public Task<PlatformResult> AddIppPrinterAsync(string name, string ippUrl, CancellationToken ct)
    {
        Calls.Add($"add_ipp {name}");
        if (FailingNames.Contains(name))
        {
            return Task.FromResult(PlatformResult.Fail("boom"));
        }

        Printers.Add(new PlatformPrinter(name, "Microsoft IPP Class Driver", ippUrl, false, "Normal", "ipp"));
        return Task.FromResult(PlatformResult.Success);
    }

    public Task<PlatformResult> AddTcpPrinterAsync(string name, string portName, string host, int port, string protocol, string lprQueue, string driver, CancellationToken ct)
    {
        Calls.Add($"add_tcp {name} {portName}");
        if (FailingNames.Contains(name))
        {
            return Task.FromResult(PlatformResult.Fail("boom"));
        }

        Printers.Add(new PlatformPrinter(name, driver, portName, false, "Normal", "tcpip"));
        return Task.FromResult(PlatformResult.Success);
    }

    public Task<PlatformResult> RemoveLocalPrinterAsync(string name, string? dmsPortName, CancellationToken ct)
    {
        Calls.Add($"remove {name}");
        Printers.RemoveAll(p => p.Name.Equals(name, StringComparison.OrdinalIgnoreCase));
        return Task.FromResult(PlatformResult.Success);
    }

    public Task<bool> DriverPresentAsync(string driver, CancellationToken ct) => Task.FromResult(Drivers.Contains(driver));

    /// <summary>Capabilities per printer (default: the real Xerox fixture) and the ticket Windows currently has.</summary>
    public string Capabilities { get; set; } = PrintFixtures.XeroxCapabilities;
    public Dictionary<string, string> Tickets { get; } = new(StringComparer.OrdinalIgnoreCase);
    public bool TaskPresent { get; set; }
    public bool SetConfigFails { get; set; }

    /// <summary>Turns the ticket written into the one Windows keeps (default: keeps it as written).</summary>
    public Func<string, string>? KeepTicket { get; set; }

    public Task<PrintConfiguration> GetPrintConfigurationAsync(string localName, CancellationToken ct)
    {
        Calls.Add($"get_config {localName}");
        return Task.FromResult(new PrintConfiguration(Capabilities, Tickets.TryGetValue(localName, out string? t) ? t : PrintFixtures.XeroxTicket));
    }

    public Task<PrintTicketWrite> SetPrintTicketAsync(string name, string ticketXml, CancellationToken ct)
    {
        Calls.Add($"set_config {name}");
        if (SetConfigFails)
        {
            return Task.FromResult(new PrintTicketWrite(false, "The parameter is incorrect.", string.Empty));
        }

        string kept = KeepTicket?.Invoke(ticketXml) ?? ticketXml;
        Tickets[name] = kept;
        return Task.FromResult(new PrintTicketWrite(true, string.Empty, kept));
    }

    public Task<PlatformResult> RegisterDefaultPrinterTaskAsync(bool start, CancellationToken ct)
    {
        Calls.Add($"default_task start={start}");
        TaskPresent = true;
        return Task.FromResult(PlatformResult.Success);
    }

    public Task<PlatformResult> RemoveDefaultPrinterTaskAsync(CancellationToken ct)
    {
        Calls.Add("remove_default_task");
        TaskPresent = false;
        return Task.FromResult(PlatformResult.Success);
    }

    public Task<bool> DefaultPrinterTaskPresentAsync(CancellationToken ct) => Task.FromResult(TaskPresent);
}

/// <summary>Print capabilities and tickets captured read-only from real printers (a Xerox GPD PCL6 IPP queue and Microsoft Print to PDF).</summary>
internal static class PrintFixtures
{
    private static string Load(string name) => File.ReadAllText(System.IO.Path.Combine(AppContext.BaseDirectory, "Printing", "Fixtures", name));

    public static string XeroxCapabilities { get; } = Load("xerox-capabilities.xml");
    public static string XeroxTicket { get; } = Load("xerox-ticket.xml");
    public static string PdfCapabilities { get; } = Load("pdf-capabilities.xml");
    public static string PdfTicket { get; } = Load("pdf-ticket.xml");
}

internal sealed class FakeWpp(bool on = false) : IWppState
{
    public bool On { get; set; } = on;

    public bool IsEnabled() => On;
}

internal sealed class FakePointAndPrint(PointAndPrintSettings settings) : IPointAndPrintReader
{
    public PointAndPrintSettings Read() => settings;
}

internal sealed class FakePaperCutHost : IPaperCutHost
{
    public string? InstallDirectory { get; set; }
    public bool OtherStartupEntry { get; set; }
    public string? RunEntry { get; set; }

    public string? FindInstallDirectory() => InstallDirectory;

    public bool HasStartupEntry() => OtherStartupEntry;

    public bool HasDmsRunEntry() => RunEntry is not null;

    public void SetDmsRunEntry(string command) => RunEntry = command;

    public void RemoveDmsRunEntry() => RunEntry = null;
}

internal sealed class TempDir : IDisposable
{
    public string Path { get; } = System.IO.Path.Combine(System.IO.Path.GetTempPath(), "dms-print-test-" + Guid.NewGuid().ToString("N"));

    public TempDir() => Directory.CreateDirectory(Path);

    public void Dispose()
    {
        try
        {
            Directory.Delete(Path, true);
        }
        catch (IOException)
        {
        }
    }
}

internal static class PrintJson
{
    public const string Hash = "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";
    public const string K1 = "11111111-1111-4111-8111-111111111111";
    public const string K2 = "22222222-2222-4222-8222-222222222222";
    public const string K3 = "33333333-3333-4333-8333-333333333333";

    public static string Ipp(string key = K1, string name = "Lab 1 Printer", string url = "ipps://print.example.org:631/printers/lab1") =>
        $"{{\"key\":\"{key}\",\"name\":\"{name}\",\"kind\":\"ipp\",\"ipp_url\":\"{url}\"}}";

    public static string Smb(string key = K2, string name = "Lab 1 Laser", string host = "print.example.org", string queue = "lab1-laser", string driver = "HP Universal Printing PCL 6") =>
        $"{{\"key\":\"{key}\",\"name\":\"{name}\",\"kind\":\"smb\",\"host\":\"{host}\",\"queue\":\"{queue}\",\"driver\":\"{driver}\"}}";

    public static string Tcp(string key = K3, string name = "Room 204", string host = "10.1.2.3", int port = 9100, string protocol = "raw", string lpr = "", string driver = "Generic / Text Only") =>
        $"{{\"key\":\"{key}\",\"name\":\"{name}\",\"kind\":\"tcpip\",\"host\":\"{host}\",\"port\":{port},\"protocol\":\"{protocol}\",\"lpr_queue\":\"{lpr}\",\"driver\":\"{driver}\"}}";

    public static string Payload(IEnumerable<string> printers, bool manage = true, string papercut = "null", string hash = Hash) =>
        $"{{\"schema\":1,\"desired_hash\":\"{hash}\",\"manage_printers\":{(manage ? "true" : "false")},\"printers\":[{string.Join(',', printers)}],\"papercut\":{papercut}}}";

    private static PrintPayload ParseJson(string json) => PrintPayload.Parse(new PayloadReader(JsonDocument.Parse(json).RootElement));

    public static PrintPayload Parse(params string[] printers) => printers.Length == 1 && printers[0].StartsWith("{\"schema\"", StringComparison.Ordinal) ? ParseJson(printers[0]) : Parse(Payload(printers));
}
