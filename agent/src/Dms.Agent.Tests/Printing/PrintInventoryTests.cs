using Dms.Agent.Core.Printing;
using Xunit;

namespace Dms.Agent.Tests.Printing;

public sealed class PrintInventoryTests : IDisposable
{
    private readonly TempDir _temp = new();

    public void Dispose() => _temp.Dispose();

    private static PointAndPrintSettings Safe => new(1, null, null, null, null);

    private Task<Dictionary<string, object?>> CollectAsync(PointAndPrintSettings settings, FakePrintPlatform? platform = null, bool wpp = false) =>
        PrintInventory.CollectAsync(platform ?? new FakePrintPlatform(), new FakePointAndPrint(settings), new FakeWpp(wpp), new PrintLedger(Path.Combine(_temp.Path, "printing")), CancellationToken.None);

    [Fact]
    public async Task ReportsThePrintersSectionShape()
    {
        var platform = new FakePrintPlatform();
        platform.Printers.Add(new PlatformPrinter("Lab 1 Printer", "Microsoft IPP Class Driver", "http://x", true, "Normal", "ipp"));
        platform.Printers.Add(new PlatformPrinter("Office", "HP", "USB001", false, "Normal", "local"));
        platform.Connections.Add(@"\\print.example.org\lab1-laser");
        var ledger = new PrintLedger(Path.Combine(_temp.Path, "printing"));
        ledger.Upsert(new LedgerPrinter { Name = "Lab 1 Printer", Kind = "ipp", Signature = "s" });

        Dictionary<string, object?> section = await PrintInventory.CollectAsync(platform, new FakePointAndPrint(Safe), new FakeWpp(true), ledger, CancellationToken.None);

        Assert.Equal(["printers", "machine_connections", "point_and_print", "weak_point_and_print", "wpp_enabled"], section.Keys.ToArray());
        var list = (List<Dictionary<string, object?>>)section["printers"]!;
        Assert.True((bool)list[0]["dms_managed"]!);
        Assert.False((bool)list[1]["dms_managed"]!);
        Assert.True((bool)list[0]["shared"]!);
        Assert.Equal("local", list[1]["kind"]);
        Assert.Equal([@"\\print.example.org\lab1-laser"], (List<string>)section["machine_connections"]!);
        Assert.True((bool)section["wpp_enabled"]!);
        var pnp = (Dictionary<string, object?>)section["point_and_print"]!;
        Assert.Equal(1, pnp["restrict_driver_installation_to_administrators"]);
        Assert.Null(pnp["no_warning_no_elevation_on_install"]);
    }

    [Fact]
    public async Task SafeSettingsAreNotFlagged()
    {
        Assert.False((bool)(await CollectAsync(Safe))["weak_point_and_print"]!);
        Assert.False((bool)(await CollectAsync(new PointAndPrintSettings(null, 0, 0, 0, 1)))["weak_point_and_print"]!);
    }

    [Theory]
    [InlineData(null, 1, null, null, null)]
    [InlineData(null, null, 1, null, null)]
    [InlineData(null, null, 2, null, null)]
    [InlineData(0, null, null, null, null)]
    [InlineData(1, null, null, 1, null)]
    [InlineData(1, null, null, null, 0)]
    public async Task WeakPointAndPrintIsFlagged(int? restrict, int? noWarn, int? update, int? namedPipe, int? privacy)
    {
        Dictionary<string, object?> section = await CollectAsync(new PointAndPrintSettings(restrict, noWarn, update, namedPipe, privacy));

        Assert.True((bool)section["weak_point_and_print"]!);
    }
}
