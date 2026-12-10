using Dms.Agent.Core.Printing;
using Xunit;

namespace Dms.Agent.Tests.Printing;

public sealed class PrintLedgerTests : IDisposable
{
    private readonly TempDir _temp = new();

    public void Dispose() => _temp.Dispose();

    [Fact]
    public void PersistsAcrossInstances()
    {
        string dir = Path.Combine(_temp.Path, "printing");
        var ledger = new PrintLedger(dir);
        ledger.Upsert(new LedgerPrinter { Name = "Lab 1 Printer", Kind = "ipp", Signature = "ipp|u", LivePort = "p", LiveDriver = "d" });
        ledger.PaperCut.Keys["server-name"] = new LedgerPaperCutKey { Written = "pc", Previous = null };
        ledger.PaperCut.RunEntryAdded = true;
        ledger.SavePaperCut();

        var again = new PrintLedger(dir);
        LedgerPrinter found = Assert.IsType<LedgerPrinter>(again.Find("lab 1 printer"));
        Assert.Equal("ipp|u", found.Signature);
        Assert.Equal("p", found.LivePort);
        Assert.True(again.PaperCut.RunEntryAdded);
        Assert.Equal("pc", again.PaperCut.Keys["server-name"].Written);
    }

    [Fact]
    public void UpsertReplacesByNameAndRemoveForgets()
    {
        var ledger = new PrintLedger(Path.Combine(_temp.Path, "printing"));
        ledger.Upsert(new LedgerPrinter { Name = "A", Kind = "ipp", Signature = "1" });
        ledger.Upsert(new LedgerPrinter { Name = "a", Kind = "ipp", Signature = "2" });
        Assert.Single(ledger.Printers);
        Assert.Equal("2", ledger.Find("A")!.Signature);

        ledger.Remove("A");
        Assert.Empty(ledger.Printers);
        Assert.Empty(new PrintLedger(Path.Combine(_temp.Path, "printing")).Printers);
    }

    [Fact]
    public void CorruptLedgerOwnsNothing()
    {
        string dir = Path.Combine(_temp.Path, "printing");
        Directory.CreateDirectory(dir);
        File.WriteAllText(Path.Combine(dir, PrintLedger.LedgerFileName), "{ not json");

        Assert.Empty(new PrintLedger(dir).Printers);
    }

    [Fact]
    public void HardensTheDirectoryAndLeavesNoTempFiles()
    {
        string dir = Path.Combine(_temp.Path, "printing");
        var hardened = new List<string>();
        var ledger = new PrintLedger(dir, hardened.Add);

        ledger.Upsert(new LedgerPrinter { Name = "A", Kind = "ipp" });

        Assert.Contains(dir, hardened);
        Assert.Equal([PrintLedger.LedgerFileName], Directory.GetFiles(dir).Select(Path.GetFileName).ToArray());
    }

    [Fact]
    public void StoresTheSignedCommandAndReadsItBackVerified()
    {
        var fixtures = new SignedFixtures();
        var ledger = new PrintLedger(Path.Combine(_temp.Path, "printing"));
        Dms.Agent.Core.Protocol.SignedCommandDto command = fixtures.Sign("print_sync", PrintJson.Payload([PrintJson.Ipp()]));

        ledger.WriteDesired(command);
        var read = ledger.ReadDesired(fixtures.NewVerifier(), fixtures.DeviceId, TimeSpan.FromDays(30));

        Assert.True(read.Ok);
        Assert.Equal(command.Envelope.CommandId, read.Command!.Envelope.CommandId);
    }
}
