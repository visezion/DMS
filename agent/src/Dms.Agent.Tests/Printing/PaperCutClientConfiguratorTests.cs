using System.Text;
using Dms.Agent.Core.Printing;
using Xunit;

namespace Dms.Agent.Tests.Printing;

public sealed class PaperCutClientConfiguratorTests : IDisposable
{
    private readonly TempDir _temp = new();
    private readonly FakePaperCutHost _host = new();
    private readonly PrintLedger _ledger;
    private readonly PaperCutClientConfigurator _configurator;
    private readonly string _config;

    public PaperCutClientConfiguratorTests()
    {
        _ledger = new PrintLedger(Path.Combine(_temp.Path, "printing"));
        _configurator = new PaperCutClientConfigurator(_host, _ledger);
        string dir = Path.Combine(_temp.Path, "PaperCut MF Client");
        Directory.CreateDirectory(dir);
        _host.InstallDirectory = dir;
        _config = Path.Combine(dir, "config.properties");
    }

    public void Dispose() => _temp.Dispose();

    private static PaperCutDesired Desired(string name = "papercut.example.org", string ip = "", string port = "9191") => new(true, name, ip, port);

    private static PaperCutDesired Absent => new(false, "", "", "");

    private string[] Lines() => File.ReadAllText(_config, Encoding.Latin1).Split("\r\n", StringSplitOptions.RemoveEmptyEntries);

    [Fact]
    public void NullMeansNotManaged_AndTouchesNothing()
    {
        Assert.Equal("not_managed", _configurator.Apply(null).Status);
        Assert.False(File.Exists(_config));
        Assert.Null(_host.RunEntry);
    }

    [Fact]
    public void NotInstalled()
    {
        _host.InstallDirectory = null;

        Assert.Equal("not_installed", _configurator.Apply(Desired()).Status);
    }

    [Fact]
    public void WritesOnlyAllowlistedKeysAndPreservesEveryOtherLine()
    {
        File.WriteAllText(_config, "# PaperCut client\r\nlanguage=tr\r\nserver-name=old.example.org\r\nunknown.key = keep me\r\n", Encoding.Latin1);

        PaperCutOutcome outcome = _configurator.Apply(Desired());

        Assert.Equal("configured", outcome.Status);
        Assert.Equal(["# PaperCut client", "language=tr", "server-name=papercut.example.org", "unknown.key = keep me", "server-port=9191"], Lines());
    }

    [Fact]
    public void CreatesTheFileWhenMissing_AndSecondRunIsUnchanged()
    {
        Assert.Equal("configured", _configurator.Apply(Desired()).Status);
        Assert.Equal(["server-name=papercut.example.org", "server-port=9191"], Lines());

        Assert.Equal("unchanged", _configurator.Apply(Desired()).Status);
    }

    [Fact]
    public void PreservesNonAsciiBytes()
    {
        File.WriteAllBytes(_config, Encoding.Latin1.GetBytes("note=café\r\n"));

        _configurator.Apply(Desired());

        Assert.Equal("note=café", Lines()[0]);
    }

    [Fact]
    public void AddsAutostartOnlyWhenNoStartupEntryExists()
    {
        _host.OtherStartupEntry = true;
        _configurator.Apply(Desired());
        Assert.Null(_host.RunEntry);
        Assert.False(_ledger.PaperCut.RunEntryAdded);

        _host.OtherStartupEntry = false;
        _configurator.Apply(Desired());
        Assert.Equal($"\"{Path.Combine(_host.InstallDirectory!, "pc-client.exe")}\" --silent --minimized", _host.RunEntry);
        Assert.True(_ledger.PaperCut.RunEntryAdded);
    }

    [Fact]
    public void UndoRestoresWhatDmsReplaced_AndRemovesWhatItAdded()
    {
        File.WriteAllText(_config, "language=tr\r\nserver-name=old.example.org\r\n", Encoding.Latin1);
        _configurator.Apply(Desired());

        PaperCutOutcome outcome = _configurator.Apply(Absent);

        Assert.Equal("removed", outcome.Status);
        Assert.Equal(["language=tr", "server-name=old.example.org"], Lines());
        Assert.Null(_host.RunEntry);
        Assert.True(_ledger.PaperCut.IsEmpty);
        Assert.Equal("unchanged", _configurator.Apply(Absent).Status);
    }

    [Fact]
    public void UndoLeavesValuesSomebodyChangedAndEntriesDmsDidNotAdd()
    {
        _host.OtherStartupEntry = true;
        _configurator.Apply(Desired());
        File.WriteAllText(_config, "server-name=admin-changed.example.org\r\nserver-port=9191\r\n", Encoding.Latin1);

        _configurator.Apply(Absent);

        Assert.Equal(["server-name=admin-changed.example.org"], Lines());
    }

    [Fact]
    public void EmptyServerIpRemovesTheLineItPreviouslyHad_AndUndoPutsItBack()
    {
        File.WriteAllText(_config, "server-ip=10.0.0.5\r\n", Encoding.Latin1);

        _configurator.Apply(Desired());
        Assert.DoesNotContain(Lines(), l => l.StartsWith("server-ip", StringComparison.Ordinal));

        _configurator.Apply(Absent);
        Assert.Contains("server-ip=10.0.0.5", Lines());
    }

    [Fact]
    public void PresentFalseWithNothingRecordedDoesNothing()
    {
        File.WriteAllText(_config, "server-name=theirs\r\n", Encoding.Latin1);

        Assert.Equal("unchanged", _configurator.Apply(Absent).Status);
        Assert.Equal(["server-name=theirs"], Lines());
    }

    [Fact]
    public void NoTempFilesAreLeftBehind()
    {
        _configurator.Apply(Desired());

        Assert.Equal(["config.properties"], Directory.GetFiles(_host.InstallDirectory!).Select(Path.GetFileName).ToArray());
    }
}
