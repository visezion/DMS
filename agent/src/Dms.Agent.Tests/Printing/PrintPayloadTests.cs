using Dms.Agent.Core.Printing;
using Dms.Agent.Core.Protection;
using Xunit;

namespace Dms.Agent.Tests.Printing;

public sealed class PrintPayloadTests
{
    [Fact]
    public void ParsesTheContractExample()
    {
        string papercut = "{\"present\":true,\"config\":{\"server-name\":\"papercut.example.org\",\"server-ip\":\"\",\"server-port\":\"9191\"}}";
        PrintPayload p = PrintJson.Parse(PrintJson.Payload([PrintJson.Ipp(), PrintJson.Smb(), PrintJson.Tcp()], papercut: papercut));

        Assert.True(p.ManagePrinters);
        Assert.Equal(3, p.Printers.Count);
        Assert.Equal(@"\\print.example.org\lab1-laser", p.Printers[1].LocalName);
        Assert.Equal("DMS_10.1.2.3_9100", p.Printers[2].PortName);
        Assert.Equal(new PaperCutDesired(true, "papercut.example.org", "", "9191"), p.PaperCut);
    }

    [Fact]
    public void PaperCutNullAndAbsentMean_NotManaged_AndPresentFalseNeedsNoConfig()
    {
        Assert.Null(PrintJson.Parse(PrintJson.Payload([])).PaperCut);
        Assert.False(PrintJson.Parse(PrintJson.Payload([], papercut: "{\"present\":false}")).PaperCut!.Present);
    }

    [Theory]
    [InlineData("Lab 1\\nPrinter")]
    [InlineData("-bad")]
    [InlineData("a\\\"b")]
    [InlineData("a;b")]
    [InlineData("")]
    public void RejectsBadPrinterNames(string name) => Assert.ThrowsAny<PayloadException>(() => PrintJson.Parse(PrintJson.Ipp(name: name)));

    [Fact]
    public void RejectsNameWithTrailingNewline() => Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Ipp(name: "Lab\\n")));

    [Theory]
    [InlineData("print.example.org\\n")]
    [InlineData("host name")]
    [InlineData("host;calc")]
    [InlineData("user@host")]
    [InlineData("[::1]")]
    [InlineData("-host")]
    [InlineData("host/share")]
    public void RejectsBadHosts(string host)
    {
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Smb(host: host)));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Tcp(host: host)));
    }

    [Theory]
    [InlineData("q\\\\x")]
    [InlineData("q/x")]
    [InlineData("-q")]
    [InlineData("q@h")]
    [InlineData("q,x")]
    [InlineData("q\\\"")]
    [InlineData("q'")]
    [InlineData(" q")]
    [InlineData("q ")]
    [InlineData("q\\tq")]
    [InlineData("q\\nq")]
    [InlineData("q q\\n")]
    [InlineData("q \\\"x\\\"")]
    [InlineData("q q;calc")]
    [InlineData("q q/x")]
    [InlineData("q q\\\\x")]
    [InlineData("q&q q")]
    public void RejectsBadQueues(string queue) => Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Smb(queue: queue)));

    [Fact]
    public void AcceptsSpacesInASharedPrinterNameButNotInOtherQueues()
    {
        PrintPayload p = PrintJson.Parse(PrintJson.Payload([PrintJson.Smb(queue: "Lab 1 Laser")]));
        Assert.Equal(@"\\print.example.org\Lab 1 Laser", p.Printers[0].LocalName);
        Assert.True(PrintRules.IsLocalName(@"\\print.example.org\Lab 1 Laser"));
        Assert.False(PrintRules.IsLocalName(@"\\print.example.org\Lab 1 Laser "));
        Assert.False(PrintRules.Queue.IsMatch("Lab 1"));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Tcp(protocol: "lpr", lpr: "lab 1")));
    }

    [Theory]
    [InlineData("HP;calc")]
    [InlineData("-Driver")]
    [InlineData("a\\\"b")]
    public void RejectsBadDrivers(string driver)
    {
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Smb(driver: driver)));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Tcp(driver: driver)));
    }

    [Fact]
    public void TcpIpNeedsADriver_AndLprNeedsAQueue()
    {
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Tcp(driver: "")));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Tcp(protocol: "lpr", lpr: "")));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Tcp(protocol: "raw", lpr: "q")));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Tcp(protocol: "ftp")));
        Assert.NotNull(PrintJson.Parse(PrintJson.Tcp(protocol: "lpr", lpr: "queue1")));
    }

    [Theory]
    [InlineData(0)]
    [InlineData(65536)]
    [InlineData(-1)]
    public void RejectsBadPorts(int port) => Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Tcp(port: port)));

    [Theory]
    [InlineData("http://print.example.org/printers/q")]
    [InlineData("file:///c:/x")]
    [InlineData("ipps://user:pw@print.example.org/printers/q")]
    [InlineData("ipps://print.example.org/printers/q?x=1")]
    [InlineData("ipps://print.example.org/printers/q#f")]
    [InlineData("ipps://print.example.org:70000/printers/q")]
    [InlineData("ipps://print.example.org/printers/../q")]
    [InlineData("ipps://print.example.org/printers/q r")]
    [InlineData("ipps://[::1]/printers/q")]
    [InlineData("ipps://print.example.org")]
    public void RejectsBadIppUrls(string url) => Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Ipp(url: url)));

    [Fact]
    public void AcceptsIppWithoutAndWithPort()
    {
        Assert.NotNull(PrintJson.Parse(PrintJson.Ipp(url: "ipp://10.0.0.5/printers/lab1")));
        Assert.NotNull(PrintJson.Parse(PrintJson.Ipp(url: "ipps://print.example.org:631/printers/lab1")));
    }

    [Fact]
    public void OneBadEntryRejectsTheWholePayload()
    {
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Ipp(), PrintJson.Smb(host: "bad host")));
    }

    [Fact]
    public void RejectsDuplicatesUnknownKindsAndBadKeys()
    {
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Ipp(), PrintJson.Ipp(key: PrintJson.K2)));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Ipp(), PrintJson.Tcp(key: PrintJson.K1)));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Ipp().Replace("\"ipp\"", "\"usb\"")));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Ipp(key: "not-a-uuid")));
    }

    [Fact]
    public void RejectsBadEnvelope()
    {
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Payload([], hash: "xyz")));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Payload([]).Replace("\"schema\":1", "\"schema\":2")));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Payload([]).Replace("\"manage_printers\":true,", string.Empty)));
        Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Payload([]).Replace("\"printers\":[]", "\"printers\":[1]")));
    }

    [Theory]
    [InlineData("{\"present\":true,\"config\":{\"server-name\":\"h;x\",\"server-ip\":\"\",\"server-port\":\"9191\"}}")]
    [InlineData("{\"present\":true,\"config\":{\"server-name\":\"h\",\"server-ip\":\"\",\"server-port\":\"99999\"}}")]
    [InlineData("{\"present\":true,\"config\":{\"server-name\":\"h\",\"server-ip\":\"\",\"server-port\":\"abc\"}}")]
    [InlineData("{\"present\":true,\"config\":{\"server-name\":\"h\",\"server-ip\":\"\",\"server-port\":\"9191\",\"evil\":\"x\"}}")]
    [InlineData("{\"present\":true,\"config\":{\"server-name\":\"h\\nserver-port=1\",\"server-ip\":\"\",\"server-port\":\"9191\"}}")]
    [InlineData("{\"present\":true}")]
    public void RejectsBadPaperCutConfig(string papercut) => Assert.Throws<PayloadException>(() => PrintJson.Parse(PrintJson.Payload([], papercut: papercut)));
}
