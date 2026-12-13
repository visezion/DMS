using System.Text;
using System.Text.Json;
using System.Xml;
using Dms.Agent.Core.Printing;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Runtime;
using Xunit;

namespace Dms.Agent.Tests.Printing;

/// <summary>Printer settings, PrintTicket and default printer of print_sync (contract: docs/strategy/PRINTING.md).</summary>
public sealed class PrintSettingsPayloadTests
{
    private const string Psk = PrintSettingsRules.Psk;

    private static string IppWith(string extra, string key = PrintJson.K1, string name = "Lab 1 Printer") =>
        PrintJson.Ipp(key, name).TrimEnd('}') + "," + extra + "}";

    private static PrintPayload ParseTop(IEnumerable<string> printers, string top) =>
        PrintJson.Parse(PrintJson.Payload(printers).TrimEnd('}') + "," + top + "}");

    [Fact]
    public void FullSettingsAreParsed()
    {
        string settings = $$$"""
            "settings":{"color":"mono","duplex":"long_edge","paper_size":"ISOA4","orientation":"landscape","collate":false,"quality":"draft","pages_per_sheet":4,
              "input_bin":{"ns":"{{{Psk}}}","name":"AutoSelect"},"media_type":{"ns":"{{{Psk}}}","name":"Plain"},
              "vendor":[{"feature":{"ns":"http://example.org/oem","name":"PageHalftone"},"option":{"ns":"http://example.org/oem","name":"Fine"}}]}
            """;
        PrinterSpec spec = PrintJson.Parse(IppWith(settings)).Printers[0];

        Assert.True(spec.HasSettings);
        PrinterSettings s = spec.Settings!;
        Assert.Equal("mono", s.Color);
        Assert.Equal("long_edge", s.Duplex);
        Assert.Equal("ISOA4", s.PaperSize);
        Assert.Equal("landscape", s.Orientation);
        Assert.False(s.Collate);
        Assert.Equal("draft", s.Quality);
        Assert.Equal(4, s.PagesPerSheet);
        Assert.Equal(new PrintQName(Psk, "AutoSelect"), s.InputBin);
        Assert.Equal(new PrintQName(Psk, "Plain"), s.MediaType);
        Assert.Single(s.Vendor);
    }

    [Theory]
    [InlineData("\"settings\":{}")]
    [InlineData("\"settings\":{\"colour\":\"mono\"}")]
    [InlineData("\"settings\":{\"color\":\"blue\"}")]
    [InlineData("\"settings\":{\"duplex\":\"both\"}")]
    [InlineData("\"settings\":{\"paper_size\":\"ISOA0\"}")]
    [InlineData("\"settings\":{\"paper_size\":\"isoa4\"}")]
    [InlineData("\"settings\":{\"orientation\":\"up\"}")]
    [InlineData("\"settings\":{\"collate\":\"yes\"}")]
    [InlineData("\"settings\":{\"quality\":\"best\"}")]
    [InlineData("\"settings\":{\"pages_per_sheet\":3}")]
    [InlineData("\"settings\":{\"pages_per_sheet\":\"4\"}")]
    [InlineData("\"settings\":{\"input_bin\":{\"ns\":\"no namespace\",\"name\":\"Tray\"}}")]
    [InlineData("\"settings\":{\"input_bin\":{\"ns\":\"http://x.org/a\",\"name\":\"1Tray\"}}")]
    [InlineData("\"settings\":{\"input_bin\":{\"ns\":\"http://x.org/a\",\"name\":\"Tray\",\"extra\":1}}")]
    [InlineData("\"settings\":{\"media_type\":{\"ns\":\"http://x.org/a\\\"><x\",\"name\":\"Plain\"}}")]
    [InlineData("\"settings\":{\"vendor\":[{\"feature\":{\"ns\":\"http://x.org/a\",\"name\":\"F\"}}]}")]
    [InlineData("\"settings\":{\"vendor\":[{\"feature\":{\"ns\":\"http://x.org/a\",\"name\":\"F\"},\"option\":{\"ns\":\"http://x.org/a\",\"name\":\"O\"}},{\"feature\":{\"ns\":\"http://x.org/a\",\"name\":\"F\"},\"option\":{\"ns\":\"http://x.org/a\",\"name\":\"P\"}}]}")]
    [InlineData("\"settings\":\"mono\"")]
    [InlineData("\"print_ticket\":\"\"")]
    [InlineData("\"print_ticket\":\"not xml\"")]
    [InlineData("\"print_ticket\":\"<x xmlns='http://schemas.microsoft.com/windows/2003/08/printing/printschemaframework'/>\"")]
    [InlineData("\"print_ticket\":\"<!DOCTYPE t [<!ENTITY e 'x'>]><psf:PrintTicket xmlns:psf='http://schemas.microsoft.com/windows/2003/08/printing/printschemaframework'>&e;</psf:PrintTicket>\"")]
    public void InvalidSettingsRejectTheWholePayload(string extra)
    {
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Payload([IppWith(extra), PrintJson.Tcp()])));
    }

    [Fact]
    public void MoreThanTwentyVendorSettingsAreRejected()
    {
        string vendor = string.Join(',', Enumerable.Range(0, 21).Select(i => $"{{\"feature\":{{\"ns\":\"http://x.org/a\",\"name\":\"F{i}\"}},\"option\":{{\"ns\":\"http://x.org/a\",\"name\":\"O\"}}}}"));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(IppWith($"\"settings\":{{\"vendor\":[{vendor}]}}")));
    }

    [Fact]
    public void SharedPrintersTakeNoSettingsOrTicket()
    {
        string smbSettings = PrintJson.Smb().TrimEnd('}') + ",\"settings\":{\"color\":\"mono\"}}";
        string smbTicket = PrintJson.Smb().TrimEnd('}') + ",\"print_ticket\":" + JsonSerializer.Serialize(PrintFixtures.XeroxTicket) + "}";
        Assert.Throws<PayloadException>(() => PrintJson.Parse(smbSettings));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(smbTicket));
    }

    [Fact]
    public void ARealTicketIsAcceptedAndAnOversizedOneIsNot()
    {
        PrinterSpec spec = PrintJson.Parse(IppWith("\"print_ticket\":" + JsonSerializer.Serialize(PrintFixtures.XeroxTicket))).Printers[0];
        Assert.Equal(PrintFixtures.XeroxTicket, spec.PrintTicket);
        Assert.Null(spec.Settings);

        string big = PrintFixtures.XeroxTicket.Replace("</psf:PrintTicket>", "<!--" + new string('x', PrintSettingsRules.MaxTicketBytes) + "--></psf:PrintTicket>", StringComparison.Ordinal);
        Assert.Throws<PayloadException>(() => PrintJson.Parse(IppWith("\"print_ticket\":" + JsonSerializer.Serialize(big))));
    }

    [Fact]
    public void UnknownPrinterFieldsAreStillTolerated()
    {
        Assert.False(PrintJson.Parse(IppWith("\"future_field\":{\"a\":1}")).Printers[0].HasSettings);
    }

    [Fact]
    public void DefaultPrinterMustBeAPrinterOfThePayload()
    {
        PrintPayload ok = ParseTop([PrintJson.Ipp(), PrintJson.Smb()], "\"default_printer\":{\"name\":\"\\\\\\\\print.example.org\\\\lab1-laser\",\"mode\":\"always\",\"stamp\":\"0123456789abcdef\"}");
        Assert.Equal(new DefaultPrinterDesired(@"\\print.example.org\lab1-laser", "always", "0123456789abcdef"), ok.DefaultPrinter);
        Assert.Equal("Lab 1 Printer", ParseTop([PrintJson.Ipp()], "\"default_printer\":{\"name\":\"lab 1 printer\",\"mode\":\"set_once\",\"stamp\":\"0123456789abcdef\"}").DefaultPrinter!.Name);
        Assert.Null(ParseTop([PrintJson.Ipp()], "\"default_printer\":null").DefaultPrinter);

        foreach (string bad in new[]
        {
            "\"default_printer\":{\"name\":\"Other\",\"mode\":\"set_once\",\"stamp\":\"0123456789abcdef\"}",
            "\"default_printer\":{\"name\":\"Lab 1 Printer\",\"mode\":\"sometimes\",\"stamp\":\"0123456789abcdef\"}",
            "\"default_printer\":{\"name\":\"Lab 1 Printer\",\"mode\":\"set_once\",\"stamp\":\"0123456789ABCDEF\"}",
            "\"default_printer\":{\"name\":\"Lab 1 Printer\",\"mode\":\"set_once\",\"stamp\":\"0123\"}",
            "\"default_printer\":{\"name\":\"Lab 1 Printer\",\"mode\":\"set_once\",\"stamp\":\"0123456789abcdef\",\"x\":1}",
            "\"default_printer\":\"Lab 1 Printer\"",
        })
        {
            Assert.Throws<PayloadException>(() => ParseTop([PrintJson.Ipp()], bad));
        }
    }

    [Fact]
    public void LocalNamesAreValidated()
    {
        Assert.True(PrintRules.IsLocalName("Lab 1 Printer"));
        Assert.True(PrintRules.IsLocalName(@"\\print.example.org\lab1-laser"));
        Assert.False(PrintRules.IsLocalName(@"\\print.example.org\lab1\x"));
        Assert.False(PrintRules.IsLocalName(@"\\http://10.0.0.1:631\q"));
        Assert.False(PrintRules.IsLocalName("x'; Remove-Printer"));
    }
}

public sealed class PrintTicketBuilderTests
{
    private const string Psk = PrintSettingsRules.Psk;
    private const string XeroxOem = "http://schemas.microsoft.com/windows/printing/oemdriverpt/Xerox_GPD_PCL6_V4_0_548_8_0_10_0_19041_4597_";
    private const string OtherBuildOem = "http://schemas.microsoft.com/windows/printing/oemdriverpt/Xerox_GPD_PCL6_V4_0_548_8_0_10_0_19041_7844_";

    private static PrinterSettings Settings(string? color = null, string? duplex = null, string? paper = null, string? orientation = null, bool? collate = null,
        string? quality = null, int? pps = null, PrintQName? bin = null, PrintQName? media = null, IReadOnlyList<VendorSetting>? vendor = null) =>
        new(color, duplex, paper, orientation, collate, quality, pps, bin, media, vendor ?? []);

    [Fact]
    public void CopiesTheOptionsOfTheRealXeroxCapabilities()
    {
        PrinterSettings settings = Settings(color: "mono", duplex: "long_edge", paper: "ISOA3", orientation: "landscape", collate: false, quality: "draft", pps: 4,
            bin: new PrintQName(OtherBuildOem, "tray-2"), media: new PrintQName(Psk, "CardStock"),
            vendor: [new VendorSetting(new PrintQName(XeroxOem, "PageXrxHalftone"), new PrintQName(XeroxOem, "XRX_HIGH_CONTRAST_HT"))]);

        PrintTicketBuild build = PrintTicketBuilder.Build(PrintFixtures.XeroxCapabilities, PrintFixtures.XeroxTicket, settings);

        // This Xerox has no Draft quality; black and white is Grayscale there (no Monochrome option).
        Assert.Equal(["quality"], build.NotSupported);
        Dictionary<string, object?> current = PrintTicketBuilder.Decode(build.TicketXml);
        Assert.Equal("grayscale", current["color"]);
        Assert.Equal("long_edge", current["duplex"]);
        Assert.Equal("ISOA3", current["paper_size"]);
        Assert.Equal("landscape", current["orientation"]);
        Assert.Equal(false, current["collate"]);
        Assert.Equal(4, current["pages_per_sheet"]);
        Assert.Equal("tray-2", ((Dictionary<string, object?>)current["input_bin"]!)["name"]);
        Assert.Equal("CardStock", ((Dictionary<string, object?>)current["media_type"]!)["name"]);
        // Scored properties come from the driver: A3 is 297 x 420 mm.
        Assert.Contains(">297000<", build.TicketXml, StringComparison.Ordinal);
        Assert.Contains(">420000<", build.TicketXml, StringComparison.Ordinal);
        Assert.Contains("XRX_HIGH_CONTRAST_HT", build.TicketXml, StringComparison.Ordinal);
        Assert.Empty(PrintTicketBuilder.Differences(build.TicketXml, build.Wanted));
        Assert.NotEmpty(PrintTicketBuilder.Differences(PrintFixtures.XeroxTicket, build.Wanted));
        // Display-only properties of the capabilities are not copied into the ticket.
        Assert.DoesNotContain("DisplayName", build.TicketXml, StringComparison.Ordinal);
        Assert.DoesNotContain("constrained", build.TicketXml, StringComparison.Ordinal);
    }

    [Fact]
    public void AddsMissingFeaturesAndDeclaresTheirNamespaces()
    {
        string bare = "<psf:PrintTicket xmlns:psf=\"http://schemas.microsoft.com/windows/2003/08/printing/printschemaframework\" version=\"1\"/>";
        PrintTicketBuild build = PrintTicketBuilder.Build(PrintFixtures.XeroxCapabilities, bare, Settings(paper: "ISOA4", pps: 2));

        Assert.Empty(build.NotSupported);
        Dictionary<string, object?> current = PrintTicketBuilder.Decode(build.TicketXml);
        Assert.Equal("ISOA4", current["paper_size"]);
        Assert.Equal(2, current["pages_per_sheet"]);
        var doc = new XmlDocument { XmlResolver = null };
        doc.LoadXml(build.TicketXml); // well-formed, every prefix declared
        Assert.Contains("xmlns:dms", build.TicketXml, StringComparison.Ordinal);
    }

    [Fact]
    public void AnotherPrinterOffersOtherThings()
    {
        PrintTicketBuild build = PrintTicketBuilder.Build(PrintFixtures.PdfCapabilities, PrintFixtures.PdfTicket, Settings(color: "color", duplex: "long_edge", paper: "NorthAmericaLetter"));

        Assert.Equal(["duplex"], build.NotSupported);
        Assert.Equal("NorthAmericaLetter", PrintTicketBuilder.Decode(build.TicketXml)["paper_size"]);
    }

    [Fact]
    public void AnUploadedTicketIsTheBaseAndItsFeaturesMustStick()
    {
        PrintTicketBuild build = PrintTicketBuilder.Build(PrintFixtures.XeroxCapabilities, PrintFixtures.XeroxTicket, null, verifyBaseTicket: true);

        Assert.Empty(build.NotSupported);
        Assert.True(build.Wanted.Count > 5);
        Assert.Equal(["print_ticket"], build.SettingsOf(build.Wanted.Keys));
    }

    [Fact]
    public void DtdsAreRefused()
    {
        string evil = "<?xml version=\"1.0\"?><!DOCTYPE x [<!ENTITY e SYSTEM \"file:///c:/windows/win.ini\">]>" + PrintFixtures.XeroxCapabilities[PrintFixtures.XeroxCapabilities.IndexOf("<psf:PrintCapabilities", StringComparison.Ordinal)..];
        Assert.ThrowsAny<XmlException>(() => PrintTicketBuilder.Build(evil, PrintFixtures.XeroxTicket, Settings(duplex: "long_edge")));
        Assert.ThrowsAny<XmlException>(() => PrintTicketBuilder.Build(PrintFixtures.XeroxTicket, PrintFixtures.XeroxTicket, Settings(duplex: "long_edge")));
    }

    [Fact]
    public void DecodesTheCurrentXeroxTicket()
    {
        Dictionary<string, object?> current = PrintTicketBuilder.Decode(PrintFixtures.XeroxTicket);

        Assert.Equal("grayscale", current["color"]);
        Assert.Equal("one_sided", current["duplex"]);
        Assert.Equal("ISOA4", current["paper_size"]);
        Assert.Equal(true, current["collate"]);
        Assert.Equal(1, current["pages_per_sheet"]);
        Assert.Equal("AutoSelect", ((Dictionary<string, object?>)current["input_bin"]!)["name"]);
    }

    [Fact]
    public void DescribesCapabilitiesWithinBounds()
    {
        List<Dictionary<string, object?>> features = PrintTicketBuilder.DescribeCapabilities(PrintFixtures.XeroxCapabilities);
        Assert.Equal(14, features.Count);
        Dictionary<string, object?> bin = features.Single(f => (string?)f["name"] == "PageInputBin");
        Assert.Equal("Paper Tray", bin["display"]);
        var options = (List<Dictionary<string, object?>>)bin["options"]!;
        Assert.Equal(26, options.Count);
        Assert.Contains(options, o => (string?)o["name"] == "tray-2" && (string?)o["display"] == "Tray 2" && (string?)o["ns"] == XeroxOem);
        var nup = (List<Dictionary<string, object?>>)features.Single(f => (string?)f["name"] == "JobNUpAllDocumentsContiguously")["options"]!;
        Assert.All(nup, o => Assert.Equal(string.Empty, o["name"]));
        Assert.Contains(nup, o => (int?)o["pages_per_sheet"] == 16);

        var sb = new StringBuilder("<psf:PrintCapabilities xmlns:psf=\"http://schemas.microsoft.com/windows/2003/08/printing/printschemaframework\" xmlns:psk=\"http://schemas.microsoft.com/windows/2003/08/printing/printschemakeywords\" xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\" xmlns:xsd=\"http://www.w3.org/2001/XMLSchema\">");
        for (int f = 0; f < 150; f++)
        {
            sb.Append($"<psf:Feature name=\"psk:F{f}\"><psf:Property name=\"psk:DisplayName\"><psf:Value xsi:type=\"xsd:string\">{new string('d', 300)}</psf:Value></psf:Property>");
            for (int o = 0; o < (f == 0 ? 250 : 1); o++)
            {
                sb.Append($"<psf:Option name=\"psk:O{o}\"/>");
            }

            sb.Append("</psf:Feature>");
        }

        sb.Append("</psf:PrintCapabilities>");
        List<Dictionary<string, object?>> bounded = PrintTicketBuilder.DescribeCapabilities(sb.ToString());
        Assert.Equal(PrintTicketBuilder.MaxFeatures, bounded.Count);
        Assert.Equal(PrintTicketBuilder.MaxOptions, ((List<Dictionary<string, object?>>)bounded[0]["options"]!).Count);
        Assert.Equal(PrintTicketBuilder.MaxText, ((string)bounded[0]["display"]!).Length);
    }
}

public sealed class PrintSettingsReconcileTests : IDisposable
{
    private const string Stamp1 = "0123456789abcdef";
    private const string Stamp2 = "fedcba9876543210";

    private readonly TempDir _temp = new();
    private readonly SignedFixtures _fixtures = new();
    private readonly FakePrintPlatform _platform = new();
    private readonly PrintLedger _ledger;
    private readonly DefaultPrinterTask _defaultPrinter;
    private readonly PrintSyncHandler _handler;

    public PrintSettingsReconcileTests()
    {
        _ledger = new PrintLedger(Path.Combine(_temp.Path, "printing"));
        _defaultPrinter = new DefaultPrinterTask(_platform, _ledger, Path.Combine(_temp.Path, "public"));
        var reconciler = new PrintReconciler(_platform, _ledger, new FakeWpp(), new PaperCutClientConfigurator(new FakePaperCutHost(), _ledger), _defaultPrinter);
        _handler = new PrintSyncHandler(reconciler, _ledger);
    }

    public void Dispose() => _temp.Dispose();

    private static string WithSettings(string printer, string settings) => printer.TrimEnd('}') + ",\"settings\":" + settings + "}";

    private static string Payload(IEnumerable<string> printers, string? defaultPrinter = null) =>
        defaultPrinter is null ? PrintJson.Payload(printers) : PrintJson.Payload(printers).TrimEnd('}') + ",\"default_printer\":" + defaultPrinter + "}";

    private async Task<JsonElement> RunAsync(string payload)
    {
        (string status, int _, object? result) = await _handler.ExecuteSignedAsync(_fixtures.Sign(PrintSyncHandler.Type, payload), CancellationToken.None);
        Assert.Equal("success", status);
        return JsonSerializer.SerializeToElement(result);
    }

    private static JsonElement SettingsOf(JsonElement result, string name) =>
        result.GetProperty("printers").EnumerateArray().First(p => p.GetProperty("name").GetString() == name).GetProperty("settings");

    private int SetConfigCalls => _platform.Calls.Count(c => c.StartsWith("set_config", StringComparison.Ordinal));

    [Fact]
    public async Task SettingsAreAppliedOnceAndThenLeftAlone()
    {
        string payload = Payload([WithSettings(PrintJson.Ipp(), "{\"duplex\":\"long_edge\",\"color\":\"mono\"}")]);

        JsonElement first = await RunAsync(payload);
        Assert.Equal("applied", SettingsOf(first, "Lab 1 Printer").GetProperty("status").GetString());
        Assert.Equal(1, SetConfigCalls);
        Assert.NotNull(_ledger.Find("Lab 1 Printer")!.SettingsHash);

        JsonElement second = await RunAsync(payload);
        Assert.Equal("unchanged", SettingsOf(second, "Lab 1 Printer").GetProperty("status").GetString());
        Assert.Equal(1, SetConfigCalls);
    }

    [Fact]
    public async Task SettingsAreWrittenAgainWhenWindowsNoLongerHasThem()
    {
        string payload = Payload([WithSettings(PrintJson.Ipp(), "{\"duplex\":\"long_edge\"}")]);
        await RunAsync(payload);
        _platform.Tickets["Lab 1 Printer"] = PrintFixtures.XeroxTicket; // someone set it back to one-sided

        JsonElement again = await RunAsync(payload);

        Assert.Equal("applied", SettingsOf(again, "Lab 1 Printer").GetProperty("status").GetString());
        Assert.Equal(2, SetConfigCalls);
    }

    [Fact]
    public async Task ChangedSettingsAreWritten()
    {
        await RunAsync(Payload([WithSettings(PrintJson.Ipp(), "{\"duplex\":\"long_edge\"}")]));
        JsonElement changed = await RunAsync(Payload([WithSettings(PrintJson.Ipp(), "{\"duplex\":\"short_edge\"}")]));

        Assert.Equal("applied", SettingsOf(changed, "Lab 1 Printer").GetProperty("status").GetString());
        Assert.Equal(2, SetConfigCalls);
        Assert.Equal("short_edge", PrintTicketBuilder.Decode(_platform.Tickets["Lab 1 Printer"])["duplex"]);
    }

    [Fact]
    public async Task PrintersDmsDidNotCreateAreNeverConfigured()
    {
        _platform.Printers.Add(new PlatformPrinter("Lab 1 Printer", "Some Driver", "USB001", false, "Normal", "local"));

        JsonElement result = await RunAsync(Payload([WithSettings(PrintJson.Ipp(), "{\"duplex\":\"long_edge\"}")]));

        Assert.Equal("conflict_existing", result.GetProperty("printers")[0].GetProperty("status").GetString());
        Assert.Equal("not_installed", SettingsOf(result, "Lab 1 Printer").GetProperty("status").GetString());
        Assert.DoesNotContain(_platform.Calls, c => c.StartsWith("get_config", StringComparison.Ordinal) || c.StartsWith("set_config", StringComparison.Ordinal));
    }

    [Fact]
    public async Task UnsupportedAndPartialSettingsAreReported()
    {
        _platform.Capabilities = PrintFixtures.PdfCapabilities;
        _platform.Tickets["Lab 1 Printer"] = PrintFixtures.PdfTicket;
        JsonElement none = await RunAsync(Payload([WithSettings(PrintJson.Ipp(), "{\"duplex\":\"long_edge\"}")]));
        Assert.Equal("not_supported", SettingsOf(none, "Lab 1 Printer").GetProperty("status").GetString());
        Assert.Equal(0, SetConfigCalls);

        JsonElement partial = await RunAsync(Payload([WithSettings(PrintJson.Ipp(), "{\"duplex\":\"long_edge\",\"paper_size\":\"ISOA4\"}")]));
        JsonElement s = SettingsOf(partial, "Lab 1 Printer");
        Assert.Equal("partial", s.GetProperty("status").GetString());
        Assert.Equal("duplex", s.GetProperty("not_supported")[0].GetString());
    }

    [Fact]
    public async Task WindowsKeepingNothingIsAFailureAndAFailedWriteToo()
    {
        _platform.KeepTicket = _ => PrintFixtures.XeroxTicket;
        JsonElement kept = await RunAsync(Payload([WithSettings(PrintJson.Ipp(), "{\"duplex\":\"long_edge\"}")]));
        Assert.Equal("failed", SettingsOf(kept, "Lab 1 Printer").GetProperty("status").GetString());
        Assert.Null(_ledger.Find("Lab 1 Printer")!.SettingsHash);

        _platform.KeepTicket = null;
        _platform.SetConfigFails = true;
        JsonElement failed = await RunAsync(Payload([WithSettings(PrintJson.Ipp(), "{\"duplex\":\"short_edge\"}")]));
        Assert.Equal("failed", SettingsOf(failed, "Lab 1 Printer").GetProperty("status").GetString());
        Assert.Contains("parameter", SettingsOf(failed, "Lab 1 Printer").GetProperty("message").GetString(), StringComparison.Ordinal);
    }

    [Fact]
    public async Task ATicketOnlyEntryIsWrittenToTcpPrinters()
    {
        string tcp = PrintJson.Tcp().TrimEnd('}') + ",\"print_ticket\":" + JsonSerializer.Serialize(PrintFixtures.XeroxTicket.Replace("psk:OneSided", "psk:TwoSidedLongEdge", StringComparison.Ordinal)) + "}";

        JsonElement result = await RunAsync(Payload([tcp]));

        Assert.Equal("applied", SettingsOf(result, "Room 204").GetProperty("status").GetString());
        Assert.Equal("long_edge", PrintTicketBuilder.Decode(_platform.Tickets["Room 204"])["duplex"]);
    }

    [Fact]
    public async Task PrintersWithoutSettingsReportNone()
    {
        JsonElement result = await RunAsync(Payload([PrintJson.Ipp()]));

        Assert.False(result.GetProperty("printers")[0].TryGetProperty("settings", out _));
        Assert.Equal("not_managed", result.GetProperty("default_printer").GetProperty("status").GetString());
        Assert.DoesNotContain(_platform.Calls, c => c.Contains("config", StringComparison.Ordinal) || c.Contains("default_task", StringComparison.Ordinal));
    }

    [Fact]
    public async Task DefaultPrinterTaskIsCreatedKeptChangedAndRemoved()
    {
        string set1 = Payload([PrintJson.Ipp()], $"{{\"name\":\"Lab 1 Printer\",\"mode\":\"set_once\",\"stamp\":\"{Stamp1}\"}}");
        JsonElement created = await RunAsync(set1);
        Assert.Equal("set", created.GetProperty("default_printer").GetProperty("status").GetString());
        Assert.Contains("default_task start=True", _platform.Calls);
        Assert.Equal("{\"printer\":\"Lab 1 Printer\",\"mode\":\"set_once\",\"stamp\":\"0123456789abcdef\"}", File.ReadAllText(_defaultPrinter.FilePath));
        Assert.Equal(Stamp1, _ledger.DefaultPrinter!.Stamp);

        _platform.Calls.Clear();
        JsonElement same = await RunAsync(set1);
        Assert.Equal("unchanged", same.GetProperty("default_printer").GetProperty("status").GetString());
        Assert.DoesNotContain(_platform.Calls, c => c.StartsWith("default_task", StringComparison.Ordinal));

        _platform.TaskPresent = false; // somebody deleted the task: put it back without running it again
        JsonElement repaired = await RunAsync(set1);
        Assert.Equal("set", repaired.GetProperty("default_printer").GetProperty("status").GetString());
        Assert.Contains("default_task start=False", _platform.Calls);

        _platform.Calls.Clear();
        await RunAsync(Payload([PrintJson.Ipp()], $"{{\"name\":\"Lab 1 Printer\",\"mode\":\"always\",\"stamp\":\"{Stamp2}\"}}"));
        Assert.Contains("default_task start=True", _platform.Calls);
        Assert.Contains("\"always\"", File.ReadAllText(_defaultPrinter.FilePath), StringComparison.Ordinal);

        JsonElement removed = await RunAsync(Payload([PrintJson.Ipp()]));
        Assert.Equal("removed", removed.GetProperty("default_printer").GetProperty("status").GetString());
        Assert.Contains("remove_default_task", _platform.Calls);
        Assert.False(File.Exists(_defaultPrinter.FilePath));
        Assert.Null(_ledger.DefaultPrinter);

        JsonElement after = await RunAsync(Payload([PrintJson.Ipp()]));
        Assert.Equal("not_managed", after.GetProperty("default_printer").GetProperty("status").GetString());
    }
}

public sealed class PrintCaptureTests
{
    private readonly SignedFixtures _fixtures = new();
    private readonly FakePrintPlatform _platform = new();

    private async Task<(string Status, JsonElement Result)> RunAsync(string payload)
    {
        (string status, int _, object? result) = await new PrintCaptureHandler(_platform).ExecuteSignedAsync(_fixtures.Sign(PrintCaptureHandler.Type, payload), CancellationToken.None);
        return (status, JsonSerializer.SerializeToElement(result));
    }

    [Fact]
    public async Task CapturesFeaturesCurrentSettingsAndTicketWithoutChangingAnything()
    {
        _platform.Printers.Add(new PlatformPrinter("Lab 1 Printer", "Microsoft IPP Class Driver", "http://x", false, "Normal", "ipp"));

        (string status, JsonElement result) = await RunAsync("{\"printer_name\":\"Lab 1 Printer\"}");

        Assert.Equal("success", status);
        Assert.Equal("Lab 1 Printer", result.GetProperty("printer_name").GetString());
        Assert.Equal(14, result.GetProperty("features").GetArrayLength());
        Assert.Equal("grayscale", result.GetProperty("current").GetProperty("color").GetString());
        Assert.Equal(PrintFixtures.XeroxTicket, result.GetProperty("print_ticket").GetString());
        Assert.False(result.GetProperty("print_ticket_truncated").GetBoolean());
        Assert.DoesNotContain(_platform.Calls, c => c.StartsWith("set_config", StringComparison.Ordinal) || c.StartsWith("default_task", StringComparison.Ordinal));
    }

    [Fact]
    public async Task AnOversizedTicketIsLeftOut()
    {
        _platform.Printers.Add(new PlatformPrinter("Lab 1 Printer", "D", "P", false, "Normal", "ipp"));
        _platform.Tickets["Lab 1 Printer"] = PrintFixtures.XeroxTicket.Replace("</psf:PrintTicket>", "<!--" + new string('x', PrintSettingsRules.MaxTicketBytes) + "--></psf:PrintTicket>", StringComparison.Ordinal);

        (_, JsonElement result) = await RunAsync("{\"printer_name\":\"Lab 1 Printer\"}");

        Assert.Equal(string.Empty, result.GetProperty("print_ticket").GetString());
        Assert.True(result.GetProperty("print_ticket_truncated").GetBoolean());
    }

    [Theory]
    [InlineData("{}", "invalid_payload")]
    [InlineData("{\"printer_name\":\"x'; Remove-Printer -Name *\"}", "invalid_payload")]
    [InlineData("{\"printer_name\":\"Not There\"}", "printer_not_found")]
    public async Task RefusesBadNamesAndMissingPrinters(string payload, string code)
    {
        (string status, JsonElement result) = await RunAsync(payload);

        Assert.Equal("failed", status);
        Assert.Equal(code, result.GetProperty("error_code").GetString());
        Assert.DoesNotContain(_platform.Calls, c => c.StartsWith("get_config", StringComparison.Ordinal));
    }
}

public sealed class PrintSettingsScriptTests : IDisposable
{
    private readonly TempDir _temp = new();

    public void Dispose() => _temp.Dispose();

    [Fact]
    public void UserScriptOnlySetsTheDefaultPrinter()
    {
        string text = PrintingScripts.UserScript.Content;
        Assert.DoesNotContain("Invoke-Expression", text);
        Assert.DoesNotContain("Invoke-WebRequest", text);
        Assert.DoesNotContain("Start-Process", text);
        Assert.Contains("SetDefaultPrinter", text);
        Assert.Contains("LegacyDefaultPrinterMode", text);
        Assert.Contains("DefaultPrinterStamp", text);
        Assert.Contains(@"$name.Replace('\', '\\').Replace(""'"", ""\'"")", text);
        Assert.Contains("\r\n", text);
    }

    [Fact]
    public async Task ScriptActionsGetTheirArgumentsAsJsonOnStdin()
    {
        var process = new RecordingPrintProcess { ScriptReply = "{\"ok\":true,\"message\":\"\",\"data\":{\"capabilities\":\"<c/>\",\"ticket\":\"<t/>\"}}" };
        var scripts = new ShippedScripts(Path.Combine(_temp.Path, "scripts"));
        var platform = new SystemPrintPlatform(process, scripts, systemDirectory: @"C:\Windows\System32", connectionKeys: () => []);

        PrintConfiguration config = await platform.GetPrintConfigurationAsync(@"\\print.example.org\lab1", CancellationToken.None);
        Assert.Equal("<c/>", config.CapabilitiesXml);
        Assert.Contains("\"action\":\"get_config\"", process.Calls[^1].Stdin, StringComparison.Ordinal);

        process.ScriptReply = "{\"ok\":true,\"message\":\"\",\"data\":{\"ticket\":\"<after/>\"}}";
        PrintTicketWrite write = await platform.SetPrintTicketAsync("Lab 1 Printer", "<psf:PrintTicket/>", CancellationToken.None);
        Assert.True(write.Ok);
        Assert.Equal("<after/>", write.TicketAfter);
        Assert.Contains("-File", process.Calls[^1].Args);
        Assert.DoesNotContain("-Command", process.Calls[^1].Args);

        process.ScriptReply = "{\"ok\":true,\"message\":\"\",\"data\":null}";
        await platform.RegisterDefaultPrinterTaskAsync(start: true, CancellationToken.None);
        using JsonDocument request = JsonDocument.Parse(process.Calls[^1].Stdin!);
        Assert.Equal("default_task", request.RootElement.GetProperty("action").GetString());
        Assert.True(request.RootElement.GetProperty("start").GetBoolean());
        Assert.EndsWith(@"WindowsPowerShell\v1.0\powershell.exe", request.RootElement.GetProperty("exe").GetString(), StringComparison.Ordinal);
        Assert.Contains("-File \"" + Path.Combine(_temp.Path, "scripts", "dms-default-printer.ps1") + "\"", request.RootElement.GetProperty("arguments").GetString(), StringComparison.Ordinal);
        Assert.True(ShippedScripts.Matches(Path.Combine(_temp.Path, "scripts", "dms-default-printer.ps1"), PrintingScripts.UserScript));

        await Assert.ThrowsAsync<ArgumentException>(() => platform.GetPrintConfigurationAsync("x'; Remove-Printer", CancellationToken.None));
        await Assert.ThrowsAsync<ArgumentException>(() => platform.SetPrintTicketAsync(@"\\h\q", "<t/>", CancellationToken.None));
    }

    [Fact]
    public void MainScriptHasTheNewActionsAndStillNoRegistryWrites()
    {
        string text = PrintingScripts.Script.Content;
        foreach (string action in new[] { "get_config", "set_config", "default_task", "default_task_status", "remove_default_task" })
        {
            Assert.Contains($"'{action}'", text);
        }

        Assert.Contains("-GroupId 'S-1-5-32-545'", text);
        Assert.Contains("-TaskPath '\\DMS\\'", text);
        Assert.DoesNotContain("Set-ItemProperty", text);
    }

    [Fact]
    public void DefaultPrinterFileContentIsPlainJson()
    {
        string content = DefaultPrinterTask.FileContent(new DefaultPrinterDesired(@"\\print.example.org\lab1", "always", "0123456789abcdef"));
        using JsonDocument doc = JsonDocument.Parse(content);
        Assert.Equal(@"\\print.example.org\lab1", doc.RootElement.GetProperty("printer").GetString());
    }
}
