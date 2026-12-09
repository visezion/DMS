using Dms.Agent.Core.Printing;
using Xunit;

namespace Dms.Agent.Tests.Printing;

public sealed class PrintRuntimeTests : IDisposable
{
    private readonly TempDir _temp = new();
    private readonly SignedFixtures _fixtures = new();
    private readonly FakePrintPlatform _platform = new();
    private readonly PrintLedger _ledger;

    public PrintRuntimeTests() => _ledger = new PrintLedger(Path.Combine(_temp.Path, "printing"));

    public void Dispose() => _temp.Dispose();

    private PrintRuntime Runtime(TimeSpan? maxAge = null)
    {
        var reconciler = new PrintReconciler(_platform, _ledger, new FakeWpp(), new PaperCutClientConfigurator(new FakePaperCutHost(), _ledger));
        return new PrintRuntime(reconciler, _ledger, _fixtures.NewVerifier(), () => _fixtures.DeviceId, () => DateTimeOffset.UtcNow, maxAge ?? TimeSpan.FromDays(30));
    }

    [Fact]
    public async Task BootReappliesTheStoredSignedState_AfterPrintersWereLost()
    {
        _ledger.WriteDesired(_fixtures.Sign("print_sync", PrintJson.Payload([PrintJson.Ipp(), PrintJson.Tcp()])));

        PrintBootResult result = await Runtime().RunOnceAsync(CancellationToken.None);

        Assert.True(result.Applied);
        Assert.Equal(2, _platform.Printers.Count);
        Assert.Equal("installed", result.Outcome!.Printers[0].Status);
    }

    [Fact]
    public async Task NoStoredStateChangesNothing()
    {
        PrintBootResult result = await Runtime().RunOnceAsync(CancellationToken.None);

        Assert.False(result.Applied);
        Assert.Empty(_platform.Calls);
    }

    [Fact]
    public async Task ExpiredStoredStateChangesNothing()
    {
        _ledger.WriteDesired(_fixtures.Sign("print_sync", PrintJson.Payload([PrintJson.Ipp()]), issuedAt: DateTimeOffset.UtcNow.AddDays(-40)));

        PrintBootResult result = await Runtime(TimeSpan.FromDays(30)).RunOnceAsync(CancellationToken.None);

        Assert.False(result.Applied);
        Assert.Equal(Dms.Agent.Core.Protocol.ErrorCodes.Expired, result.Reason);
        Assert.Empty(_platform.Calls);
    }

    [Fact]
    public async Task StateForAnotherDeviceWrongTypeOrTamperedChangesNothing()
    {
        _ledger.WriteDesired(_fixtures.Sign("print_sync", PrintJson.Payload([PrintJson.Ipp()]), deviceId: Guid.NewGuid().ToString()));
        Assert.False((await Runtime().RunOnceAsync(CancellationToken.None)).Applied);

        _ledger.WriteDesired(_fixtures.Sign("apply_policy", PrintJson.Payload([PrintJson.Ipp()])));
        Assert.Equal("wrong_type", (await Runtime().RunOnceAsync(CancellationToken.None)).Reason);

        _ledger.WriteDesired(_fixtures.Sign("print_sync", PrintJson.Payload([PrintJson.Ipp()])));
        File.WriteAllText(_ledger.DesiredPath, File.ReadAllText(_ledger.DesiredPath).Replace("Lab 1 Printer", "Evil Printer"));
        Assert.False((await Runtime().RunOnceAsync(CancellationToken.None)).Applied);

        File.WriteAllText(_ledger.DesiredPath, PrintJson.Payload([PrintJson.Ipp()]));
        Assert.False((await Runtime().RunOnceAsync(CancellationToken.None)).Applied);
        Assert.Empty(_platform.Calls);
    }

    [Fact]
    public async Task StartRunsOnceInTheBackground()
    {
        _ledger.WriteDesired(_fixtures.Sign("print_sync", PrintJson.Payload([PrintJson.Ipp()])));
        PrintRuntime runtime = Runtime();

        runtime.Start(CancellationToken.None);
        runtime.Start(CancellationToken.None);
        for (int i = 0; i < 100 && _platform.Printers.Count == 0; i++)
        {
            await Task.Delay(50);
        }

        Assert.Single(_platform.Printers);
        Assert.Single(_platform.Calls);
    }
}
