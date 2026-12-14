using System.Text.Json;
using Dms.Agent.Core.Printing;
using Dms.Agent.Core.Runtime;
using Xunit;

namespace Dms.Agent.Tests.Printing;

internal sealed class RecordingPrintProcess : IPrintProcess
{
    public List<(string Exe, string[] Args, string? Stdin)> Calls { get; } = [];
    public string ScriptReply { get; set; } = "{\"ok\":true,\"message\":\"\",\"data\":null}";

    public Task<PrintProcessResult> RunAsync(string exe, IReadOnlyList<string> args, string? stdin, TimeSpan timeout, CancellationToken ct)
    {
        Calls.Add((exe, args.ToArray(), stdin));
        return Task.FromResult(new PrintProcessResult(0, Path.GetFileName(exe) == "powershell.exe" ? ScriptReply : string.Empty, string.Empty, false));
    }
}

public sealed class PrintSyncHandlerTests : IDisposable
{
    private readonly TempDir _temp = new();
    private readonly SignedFixtures _fixtures = new();
    private readonly FakePrintPlatform _platform = new();
    private readonly FakeWpp _wpp = new();
    private readonly FakePaperCutHost _pcHost = new();
    private readonly PrintLedger _ledger;
    private readonly PrintSyncHandler _handler;

    public PrintSyncHandlerTests()
    {
        _ledger = new PrintLedger(Path.Combine(_temp.Path, "printing"));
        _handler = new PrintSyncHandler(NewReconciler(_platform), _ledger);
    }

    public void Dispose() => _temp.Dispose();

    private PrintReconciler NewReconciler(IPrintPlatform platform) => new(platform, _ledger, _wpp, new PaperCutClientConfigurator(_pcHost, _ledger));

    private async Task<(string Status, JsonElement Result)> RunAsync(string payload, PrintSyncHandler? handler = null)
    {
        (string status, int _, object? result) = await (handler ?? _handler).ExecuteSignedAsync(_fixtures.Sign(PrintSyncHandler.Type, payload), CancellationToken.None);
        return (status, JsonSerializer.SerializeToElement(result));
    }

    private static string StatusOf(JsonElement result, string name) =>
        result.GetProperty("printers").EnumerateArray().First(p => p.GetProperty("name").GetString() == name).GetProperty("status").GetString()!;

    private ShippedScripts Scripts() => new(Path.Combine(_temp.Path, "scripts"));

    [Fact]
    public async Task InstallsAllKindsAndReportsTheContractResult()
    {
        (string status, JsonElement result) = await RunAsync(PrintJson.Payload([PrintJson.Ipp(), PrintJson.Smb(), PrintJson.Tcp()]));

        Assert.Equal("success", status);
        Assert.Equal(PrintJson.Hash, result.GetProperty("desired_hash").GetString());
        Assert.Equal("installed", StatusOf(result, "Lab 1 Printer"));
        Assert.Equal("pending_logon", StatusOf(result, "Lab 1 Laser"));
        Assert.Equal("installed", StatusOf(result, "Room 204"));
        Assert.Equal(0, result.GetProperty("removed").GetArrayLength());
        Assert.Equal("not_managed", result.GetProperty("papercut").GetProperty("status").GetString());
        Assert.False(result.GetProperty("wpp").GetBoolean());
        Assert.Equal(3, _ledger.Printers.Count);
        Assert.True(_ledger.HasDesired());
    }

    [Fact]
    public async Task IsIdempotent_NothingIsAddedTwice()
    {
        string payload = PrintJson.Payload([PrintJson.Ipp(), PrintJson.Smb(), PrintJson.Tcp()]);
        await RunAsync(payload);
        _platform.Printers.Add(new PlatformPrinter(@"\\print.example.org\lab1-laser", "HP", "port", false, "Normal", "smb"));
        _platform.Calls.Clear();

        (_, JsonElement second) = await RunAsync(payload);

        Assert.Empty(_platform.Calls);
        Assert.Equal("installed", StatusOf(second, "Lab 1 Printer"));
        Assert.Equal("installed", StatusOf(second, "Lab 1 Laser"));
        Assert.Equal("installed", StatusOf(second, "Room 204"));
    }

    [Fact]
    public async Task NeverTouchesPrintersThatAreNotInTheLedger()
    {
        _platform.Printers.Add(new PlatformPrinter("Office Laser", "HP", "IP_10.0.0.9", false, "Normal", "tcpip"));
        _platform.Printers.Add(new PlatformPrinter("Lab 1 Printer", "Other Driver", "USB001", false, "Normal", "local"));

        (_, JsonElement result) = await RunAsync(PrintJson.Payload([PrintJson.Ipp()]));
        Assert.Equal("conflict_existing", StatusOf(result, "Lab 1 Printer"));

        await RunAsync(PrintJson.Payload([]));
        Assert.DoesNotContain(_platform.Calls, c => c.StartsWith("remove", StringComparison.Ordinal));
        Assert.Equal(2, _platform.Printers.Count);
    }

    [Fact]
    public async Task RemovesOnlyLedgerOwnedPrintersNoLongerDesired()
    {
        await RunAsync(PrintJson.Payload([PrintJson.Ipp(), PrintJson.Tcp(), PrintJson.Smb()]));
        _platform.Printers.Add(new PlatformPrinter("Office Laser", "HP", "IP_10.0.0.9", false, "Normal", "tcpip"));
        _platform.Calls.Clear();

        (_, JsonElement result) = await RunAsync(PrintJson.Payload([]));

        var removed = result.GetProperty("removed").EnumerateArray().ToDictionary(r => r.GetProperty("name").GetString()!, r => r.GetProperty("status").GetString()!);
        Assert.Equal("removed", removed["Lab 1 Printer"]);
        Assert.Equal("removed", removed["Room 204"]);
        Assert.Equal("pending_removal_logon", removed["Lab 1 Laser"]);
        Assert.Contains("gd print.example.org lab1-laser", _platform.Calls);
        Assert.Single(_platform.Printers, p => p.Name == "Office Laser");
        Assert.Empty(_ledger.Printers);
    }

    [Fact]
    public async Task ChangedPrinterIsNeverRemoved()
    {
        await RunAsync(PrintJson.Payload([PrintJson.Tcp()]));
        _platform.Printers[0] = _platform.Printers[0] with { Port = "IP_192.168.0.77" };
        _platform.Calls.Clear();

        (_, JsonElement result) = await RunAsync(PrintJson.Payload([]));

        Assert.DoesNotContain(_platform.Calls, c => c.StartsWith("remove", StringComparison.Ordinal));
        Assert.Equal("failed", result.GetProperty("removed")[0].GetProperty("status").GetString());
        Assert.Single(_platform.Printers);
    }

    [Fact]
    public async Task ManagePrintersFalse_AddsAndRemovesNothing()
    {
        await RunAsync(PrintJson.Payload([PrintJson.Ipp()]));
        _platform.Calls.Clear();

        (string status, JsonElement result) = await RunAsync(PrintJson.Payload([], manage: false));

        Assert.Equal("success", status);
        Assert.Empty(_platform.Calls);
        Assert.Equal(0, result.GetProperty("printers").GetArrayLength());
        Assert.Single(_ledger.Printers);
    }

    [Fact]
    public async Task WindowsProtectedPrintMode_RefusesSmbAndTcpIpButNotIpp()
    {
        _wpp.On = true;

        (_, JsonElement result) = await RunAsync(PrintJson.Payload([PrintJson.Ipp(), PrintJson.Smb(), PrintJson.Tcp()]));

        Assert.Equal("installed", StatusOf(result, "Lab 1 Printer"));
        Assert.Equal("refused_wpp", StatusOf(result, "Lab 1 Laser"));
        Assert.Equal("refused_wpp", StatusOf(result, "Room 204"));
        Assert.True(result.GetProperty("wpp").GetBoolean());
        Assert.DoesNotContain(_platform.Calls, c => c.StartsWith("ga", StringComparison.Ordinal) || c.StartsWith("add_tcp", StringComparison.Ordinal));
    }

    [Fact]
    public async Task InvalidPayloadChangesNothing()
    {
        (string status, JsonElement result) = await RunAsync(PrintJson.Payload([PrintJson.Ipp(), PrintJson.Smb(host: "bad;host")]));

        Assert.Equal("failed", status);
        Assert.Equal("invalid_payload", result.GetProperty("error_code").GetString());
        Assert.Empty(_platform.Calls);
        Assert.Empty(_ledger.Printers);
        Assert.False(_ledger.HasDesired());
    }

    [Fact]
    public async Task PartialFailures_AreSuccessWithPerPrinterFailed()
    {
        _platform.FailingNames.Add("Lab 1 Printer");
        string missingDriver = PrintJson.Tcp(key: "44444444-4444-4444-8444-444444444444", name: "Room 205", driver: "Missing Driver");

        (string status, JsonElement result) = await RunAsync(PrintJson.Payload([PrintJson.Ipp(), PrintJson.Tcp(), missingDriver]));

        Assert.Equal("success", status);
        Assert.Equal("failed", StatusOf(result, "Lab 1 Printer"));
        Assert.Equal("installed", StatusOf(result, "Room 204"));
        Assert.Equal("failed", StatusOf(result, "Room 205"));
        Assert.Contains("driver not installed", result.GetProperty("printers").EnumerateArray().First(p => p.GetProperty("name").GetString() == "Room 205").GetProperty("message").GetString());
        Assert.Single(_ledger.Printers);
    }

    [Fact]
    public async Task SmbWithMissingDriverFails_AndSmbConnectionNotInLedgerIsConflict()
    {
        _platform.Drivers.Clear();
        (_, JsonElement first) = await RunAsync(PrintJson.Payload([PrintJson.Smb()]));
        Assert.Equal("failed", StatusOf(first, "Lab 1 Laser"));
        Assert.DoesNotContain(_platform.Calls, c => c.StartsWith("ga", StringComparison.Ordinal));

        _platform.Drivers.Add("HP Universal Printing PCL 6");
        _platform.Connections.Add(@"\\print.example.org\lab1-laser");
        (_, JsonElement second) = await RunAsync(PrintJson.Payload([PrintJson.Smb()]));
        Assert.Equal("conflict_existing", StatusOf(second, "Lab 1 Laser"));
    }

    [Fact]
    public async Task PlatformFailingEntirely_IsAFailedJob()
    {
        _platform.ListThrows = true;

        (string status, JsonElement result) = await RunAsync(PrintJson.Payload([PrintJson.Ipp()]));

        Assert.Equal("failed", status);
        Assert.Equal("platform_failed", result.GetProperty("error_code").GetString());
    }

    [Fact]
    public async Task SystemPlatform_BuildsExactPrintUiArgumentLists()
    {
        var process = new RecordingPrintProcess();
        var platform = new SystemPrintPlatform(process, Scripts(), @"C:\Windows\System32", () => []);

        PlatformResult ga = await platform.AddMachineConnectionAsync("print.example.org", "lab1-laser", CancellationToken.None);
        PlatformResult gd = await platform.RemoveMachineConnectionAsync("print.example.org", "lab1-laser", CancellationToken.None);

        Assert.True(ga.Ok && gd.Ok);
        Assert.Equal(2, process.Calls.Count);
        Assert.Equal(@"C:\Windows\System32\rundll32.exe", process.Calls[0].Exe);
        Assert.Equal(["printui.dll,PrintUIEntry", "/ga", @"/n\\print.example.org\lab1-laser", "/q"], process.Calls[0].Args);
        Assert.Equal(["printui.dll,PrintUIEntry", "/gd", @"/n\\print.example.org\lab1-laser", "/q"], process.Calls[1].Args);
        Assert.Null(process.Calls[0].Stdin);
    }

    [Fact]
    public async Task SystemPlatform_GivesAShareNameWithASpaceAsItsOwnArgument()
    {
        var process = new RecordingPrintProcess();
        var platform = new SystemPrintPlatform(process, Scripts(), @"C:\Windows\System32", () => []);

        await platform.AddMachineConnectionAsync("print.example.org", "Lab 1 Laser", CancellationToken.None);

        Assert.Equal(["printui.dll,PrintUIEntry", "/ga", "/n", @"\\print.example.org\Lab 1 Laser", "/q"], process.Calls[0].Args);
        Assert.Throws<ArgumentException>(() => SystemPrintPlatform.PrintUiArguments("/ga", "print.example.org", "Lab\" /x"));
        Assert.Throws<ArgumentException>(() => SystemPrintPlatform.PrintUiArguments("/ga", "print.example.org", "Lab "));
    }

    [Fact]
    public async Task FullStackWithSystemPlatform_AddsTheSmbConnectionThroughPrintUi()
    {
        var process = new RecordingPrintProcess { ScriptReply = "{\"ok\":true,\"message\":\"\",\"data\":[]}" };
        var handler = new PrintSyncHandler(NewReconciler(new SystemPrintPlatform(process, Scripts(), @"C:\Windows\System32", () => [])), _ledger);

        (_, JsonElement result) = await RunAsync(PrintJson.Payload([PrintJson.Smb(driver: "")]), handler);

        Assert.Equal("pending_logon", StatusOf(result, "Lab 1 Laser"));
        Assert.Contains(process.Calls, c => c.Exe.EndsWith("rundll32.exe", StringComparison.Ordinal) && c.Args[1] == "/ga" && c.Args[2] == @"/n\\print.example.org\lab1-laser");
    }

    [Fact]
    public async Task SystemPlatform_RunsTheScriptWithFileAndJsonOnStdin_NeverCommand()
    {
        var process = new RecordingPrintProcess();
        var platform = new SystemPrintPlatform(process, Scripts(), @"C:\Windows\System32", () => []);

        PlatformResult result = await platform.AddIppPrinterAsync("Lab 1 Printer", "ipps://print.example.org:631/printers/lab1", CancellationToken.None);

        Assert.True(result.Ok);
        (string exe, string[] args, string? stdin) = Assert.Single(process.Calls);
        Assert.EndsWith("powershell.exe", exe);
        Assert.Contains("-File", args);
        Assert.DoesNotContain("-Command", args);
        Assert.DoesNotContain("-EncodedCommand", args);
        Assert.EndsWith("dms-printing.ps1", args[^1]);
        using JsonDocument request = JsonDocument.Parse(stdin!);
        Assert.Equal("add_ipp", request.RootElement.GetProperty("action").GetString());
        Assert.True(File.Exists(args[^1]));
    }

    [Fact]
    public async Task SystemPlatform_RefusesInvalidValuesBeforeRunningAnything()
    {
        var process = new RecordingPrintProcess();
        var platform = new SystemPrintPlatform(process, Scripts(), @"C:\Windows\System32", () => []);

        await Assert.ThrowsAsync<ArgumentException>(() => platform.AddMachineConnectionAsync("host name", "q", CancellationToken.None));
        await Assert.ThrowsAsync<ArgumentException>(() => platform.AddMachineConnectionAsync("host", "q /x", CancellationToken.None));
        await Assert.ThrowsAsync<ArgumentException>(() => platform.AddIppPrinterAsync("n", "http://x/y", CancellationToken.None));
        await Assert.ThrowsAsync<ArgumentException>(() => platform.RemoveLocalPrinterAsync("n", "NotDms", CancellationToken.None));
        Assert.Empty(process.Calls);
    }

    [Fact]
    public void ConnectionKeyNamesAndClassification()
    {
        Assert.Equal(@"\\h\q", SystemPrintPlatform.ConnectionFromKeyName(",,h,q"));
        Assert.Null(SystemPrintPlatform.ConnectionFromKeyName("garbage"));
        Assert.Equal("smb", SystemPrintPlatform.Classify(@"\\h\q", "d", "p"));
        Assert.Equal("tcpip", SystemPrintPlatform.Classify("n", "d", "DMS_10.0.0.1_9100"));
        Assert.Equal("ipp", SystemPrintPlatform.Classify("n", "Microsoft IPP Class Driver", "http://x"));
        Assert.Equal("local", SystemPrintPlatform.Classify("n", "d", "USB001"));
        Assert.Equal("other", SystemPrintPlatform.Classify("Microsoft Print to PDF", "d", "WSD-1234"));
    }

    [Fact]
    public void ShippedScriptHasNoCommandInvocationOrRegistryWrites()
    {
        string text = PrintingScripts.Script.Content;
        Assert.DoesNotContain("Invoke-Expression", text);
        Assert.DoesNotContain("Set-ItemProperty", text);
        Assert.DoesNotContain("New-ItemProperty", text);
        Assert.DoesNotContain("-InfPath", text);
        Assert.DoesNotContain("Add-PrinterDriver", text);
    }
}
