using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>
/// The real <see cref="WindowsOfflineImage"/> registry writes over a scripted <c>reg.exe</c>. Lab finding E-lab-5: a backspace character had
/// slipped into the read-back pattern, so every offline DWORD write failed its read-back on the lab PC after a 40-minute capture, while
/// every provisioning test (over <see cref="FakeOfflineImage"/>) stayed green.
/// </summary>
public sealed class OfflineRegistryReadBackTests
{
    private static readonly OfflineSession Session = new(@"C:\DMSNative\tmp\mnt", null);

    private static (WindowsOfflineImage Image, FakeProcessRunner Runner) Rig(string queryOutput)
    {
        var runner = new FakeProcessRunner();
        runner.When(r => r.FileName.EndsWith("reg.exe", StringComparison.OrdinalIgnoreCase) && r.Arguments[0] is "load" or "add" or "unload",
            new ProcessResult(0, "The operation completed successfully.", string.Empty));
        runner.When(r => r.FileName.EndsWith("reg.exe", StringComparison.OrdinalIgnoreCase) && r.Arguments[0] == "query" && r.Arguments[1].EndsWith(@"\Select"),
            new ProcessResult(0, "\r\nHKEY_LOCAL_MACHINE\\DMSOFFLINE\\Select\r\n    Current    REG_DWORD    0x1\r\n\r\n", string.Empty));
        runner.When(r => r.FileName.EndsWith("reg.exe", StringComparison.OrdinalIgnoreCase) && r.Arguments[0] == "query",
            new ProcessResult(0, queryOutput, string.Empty));
        return (new WindowsOfflineImage(new StubVirtualDisks(new FakeOfflineImage(new VhdxWorld())), runner, new FakePlatform()), runner);
    }

    [Theory]
    [InlineData(0, "    HibernateEnabled    REG_DWORD    0x0")]
    [InlineData(4, "    HibernateEnabled    REG_DWORD    0x4")]
    [InlineData(31, "    HibernateEnabled    REG_DWORD    0x1f")]
    public async Task A_value_that_reg_prints_back_is_accepted(int value, string line)
    {
        (WindowsOfflineImage image, FakeProcessRunner runner) = Rig($"\r\nHKEY_LOCAL_MACHINE\\DMSOFFLINE\\ControlSet001\\Control\\Power\r\n{line}\r\n\r\n");

        string? error = await image.SetSystemDwordAsync(Session, @"Control\Power", "HibernateEnabled", value, CancellationToken.None);

        Assert.Null(error);
        Assert.Contains(runner.Requests, r => r.Arguments[0] == "add" && r.Arguments[1] == @"HKLM\DMSOFFLINE\ControlSet001\Control\Power");
        Assert.Contains(runner.Requests, r => r.Arguments[0] == "unload");
    }

    [Fact]
    public async Task A_different_value_fails_and_the_message_says_what_reg_printed()
    {
        (WindowsOfflineImage image, _) = Rig("\r\nHKEY_LOCAL_MACHINE\\DMSOFFLINE\\ControlSet001\\Control\\Power\r\n    HibernateEnabled    REG_DWORD    0x1\r\n");

        string? error = await image.SetSystemDwordAsync(Session, @"Control\Power", "HibernateEnabled", 0, CancellationToken.None);

        Assert.NotNull(error);
        Assert.Contains("could not be read back", error);
        Assert.Contains("REG_DWORD    0x1", error);
    }

    [Theory]
    [InlineData("    HiberbootEnabled    REG_DWORD    0x0", 0)]
    [InlineData("HiberbootEnabled REG_DWORD 0x10", 16)]
    [InlineData("    HiberbootEnabledX    REG_DWORD    0x0", null)]
    [InlineData("    HiberbootEnabled    REG_SZ    0x0", null)]
    [InlineData("", null)]
    public void ReadDword_parses_only_the_named_dword(string output, int? expected) =>
        Assert.Equal(expected, WindowsOfflineImage.ReadDword(output, "HiberbootEnabled"));
}
